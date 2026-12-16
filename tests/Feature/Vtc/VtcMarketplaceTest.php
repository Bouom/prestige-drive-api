<?php

namespace Tests\Feature\Vtc;

use App\Models\DriverProfile;
use App\Models\LicenseType;
use App\Models\User;
use App\Models\UserType;
use App\Models\Vehicle;
use App\Models\VehicleBrand;
use App\Models\VehicleModel;
use App\Models\VtcCategory;
use App\Models\VtcProviderProfile;
use App\Models\VtcRide;
use App\Models\VtcVehicleProfile;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class VtcMarketplaceTest extends TestCase
{
    use RefreshDatabase;

    private VtcCategory $berline;

    private User $client;

    private User $admin;

    private VehicleModel $model;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('public');
        config(['lcp.vtc.enabled' => true]);

        $this->berline = VtcCategory::create(['code' => 'berline', 'name' => 'Berline', 'max_passengers' => 4, 'max_luggage' => 3]);
        $brand = VehicleBrand::create(['name' => 'Mercedes-Benz', 'slug' => 'mercedes-benz', 'is_active' => true]);
        $this->model = VehicleModel::create(['vehicle_brand_id' => $brand->id, 'name' => 'Classe E', 'slug' => 'classe-e', 'is_active' => true]);

        $clientType = UserType::firstOrCreate(['name' => 'client'], ['display_name' => 'Client', 'is_admin' => false]);
        $adminType = UserType::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'is_admin' => true]);
        $this->client = User::factory()->create(['user_type_id' => $clientType->id]);
        $this->admin = User::factory()->create(['user_type_id' => $adminType->id]);
    }

    /** An active Paris driver with a validated Berline. */
    private function driver(string $plate = 'AA-001-AA'): User
    {
        $driverType = UserType::firstOrCreate(['name' => 'driver'], ['display_name' => 'Chauffeur', 'is_admin' => false]);
        $license = LicenseType::firstOrCreate(['code' => 'B'], ['name' => 'Permis B', 'is_active' => true]);
        $user = User::factory()->create(['user_type_id' => $driverType->id]);
        $profile = DriverProfile::create([
            'uuid' => (string) Str::uuid(), 'user_id' => $user->id, 'license_type_id' => $license->id,
            'license_number' => 'LIC-'.$plate, 'employment_type' => 'independent',
        ]);

        $provider = VtcProviderProfile::create([
            'provider_type' => 'independent', 'driver_profile_id' => $profile->id, 'status' => 'active',
            'activity_departments' => ['75', '92', '93', '94'],
        ]);
        $provider->categories()->attach($this->berline->id);

        $vehicle = Vehicle::create([
            'vehicle_model_id' => $this->model->id, 'license_plate' => $plate, 'year' => 2022, 'color' => 'Noir',
            'fuel_type' => 'hybrid', 'transmission' => 'automatic', 'passenger_capacity' => 4, 'luggage_capacity' => 3,
            'vehicle_class' => 'business', 'current_driver_id' => $profile->id,
        ]);
        $vtcVehicle = VtcVehicleProfile::create([
            'vehicle_id' => $vehicle->id, 'vtc_provider_profile_id' => $provider->id, 'body_type' => 'berline', 'status' => 'validated',
        ]);
        $vtcVehicle->categories()->attach($this->berline->id);
        $provider->update(['selected_vtc_vehicle_profile_id' => $vtcVehicle->id]);

        return $user;
    }

    private function ride(Carbon $at, array $overrides = []): VtcRide
    {
        return VtcRide::create(array_merge([
            'customer_id' => $this->client->id,
            'ride_type' => 'scheduled',
            'vtc_category_id' => $this->berline->id,
            'pickup_address' => 'Gare de Lyon, Paris', 'pickup_latitude' => 48.8443, 'pickup_longitude' => 2.3744,
            'dropoff_address' => 'La Défense', 'dropoff_latitude' => 48.8918, 'dropoff_longitude' => 2.2384,
            'estimated_distance_km' => 15, 'estimated_duration_min' => 40,
            'scheduled_at' => $at,
            'passenger_count' => 2,
            'fare' => 50, 'subtotal' => 50, 'taxes' => 10, 'final_price' => 60, 'platform_fee' => 20, 'driver_earnings' => 40,
            'pricing' => [], 'payment_channel' => 'card', 'payment_status' => 'paid', 'amount_paid' => 60,
            'status' => 'awaiting_driver',
        ], $overrides));
    }

    private function offers(User $driver): array
    {
        return $this->actingAs($driver, 'api')->getJson('/api/vtc/driver/marketplace')->assertOk()->json('data');
    }

    public function test_offers_respect_the_zone_and_hide_the_client(): void
    {
        $driver = $this->driver();
        $paris = $this->ride(now()->addDays(2));
        $this->ride(now()->addDays(2), ['pickup_latitude' => 43.2965, 'pickup_longitude' => 5.3698, 'pickup_address' => 'Marseille']);

        $offers = $this->offers($driver);

        $this->assertCount(1, $offers);
        $this->assertEquals($paris->uuid, $offers[0]['id']);
        $this->assertTrue($offers[0]['can_claim']);
        $this->assertArrayNotHasKey('customer', $offers[0]);
    }

    public function test_rides_more_than_ten_days_ahead_are_locked(): void
    {
        $driver = $this->driver();
        $ride = $this->ride(now()->addDays(12));

        $offer = $this->offers($driver)[0];
        $this->assertTrue($offer['locked']);
        $this->assertFalse($offer['can_claim']);

        $this->actingAs($driver, 'api')->postJson("/api/vtc/driver/marketplace/{$ride->uuid}/claim")->assertStatus(409);
    }

    public function test_first_driver_to_confirm_wins(): void
    {
        $first = $this->driver('AA-001-AA');
        $second = $this->driver('BB-002-BB');
        $ride = $this->ride(now()->addDays(3));

        $this->actingAs($first, 'api')->postJson("/api/vtc/driver/marketplace/{$ride->uuid}/claim")
            ->assertOk()->assertJsonPath('data.status', 'assigned');
        $this->actingAs($second, 'api')->postJson("/api/vtc/driver/marketplace/{$ride->uuid}/claim")->assertStatus(409);
    }

    public function test_two_hour_gap_unless_pickup_is_the_previous_dropoff(): void
    {
        $driver = $this->driver();
        $profileId = $driver->driverProfile->id;
        $at = now()->addDays(2)->setTime(9, 0);

        // Booked 9:00 → 9:40, ends at La Défense.
        $this->ride($at, ['status' => 'assigned', 'driver_id' => $profileId]);

        // 10:30 from Gare de Lyon: under 2 h after the previous ride → refused.
        $tooClose = $this->ride($at->copy()->setTime(10, 30));
        // 10:00 from La Défense, where the previous ride ended → allowed.
        $samePlace = $this->ride($at->copy()->setTime(10, 0), ['pickup_latitude' => 48.8918, 'pickup_longitude' => 2.2384]);

        $this->actingAs($driver, 'api')->postJson("/api/vtc/driver/marketplace/{$tooClose->uuid}/claim")->assertStatus(409);
        $this->actingAs($driver, 'api')->postJson("/api/vtc/driver/marketplace/{$samePlace->uuid}/claim")->assertOk();
    }

    public function test_admin_may_assign_against_the_gap_rule_and_withdraw(): void
    {
        $driver = $this->driver();
        $at = now()->addDays(2)->setTime(9, 0);
        $this->ride($at, ['status' => 'assigned', 'driver_id' => $driver->driverProfile->id]);
        $ride = $this->ride($at->copy()->setTime(10, 30));
        $providerId = VtcProviderProfile::first()->uuid;

        $this->actingAs($this->admin, 'api')->postJson("/api/admin/vtc/rides/{$ride->uuid}/assign", ['provider_id' => $providerId])
            ->assertOk()->assertJsonPath('data.status', 'assigned');

        $this->actingAs($this->admin, 'api')->postJson("/api/admin/vtc/rides/{$ride->uuid}/withdraw", ['reason' => 'Réorganisation'])
            ->assertOk()->assertJsonPath('data.status', 'awaiting_driver');
        $this->assertNull($ride->fresh()->driver_id);
    }

    public function test_driver_withdrawal_puts_the_ride_back_online(): void
    {
        $driver = $this->driver();
        $ride = $this->ride(now()->addDays(3));
        $this->actingAs($driver, 'api')->postJson("/api/vtc/driver/marketplace/{$ride->uuid}/claim")->assertOk();

        $this->actingAs($driver, 'api')->postJson("/api/vtc/driver/rides/{$ride->uuid}/withdraw", ['reason' => 'Empêchement personnel'])->assertOk();

        $this->assertEquals('awaiting_driver', $ride->fresh()->status);
        $this->assertCount(1, $this->offers($driver));
    }

    public function test_claim_inside_24_hours_sends_contacts_at_once(): void
    {
        $driver = $this->driver();
        $ride = $this->ride(now()->addHours(6));

        $this->actingAs($driver, 'api')->postJson("/api/vtc/driver/marketplace/{$ride->uuid}/claim")->assertOk();

        $this->assertNotNull($ride->fresh()->details_sent_at);
    }

    public function test_start_needs_the_five_photos_then_complete(): void
    {
        $driver = $this->driver();
        $ride = $this->ride(now()->addHour(), ['status' => 'assigned', 'driver_id' => $driver->driverProfile->id]);

        $this->actingAs($driver, 'api')->postJson("/api/vtc/driver/rides/{$ride->uuid}/start", ['comment' => 'RAS'])->assertStatus(422);

        $photos = fn () => collect(['main', 'front', 'rear', 'left', 'right'])
            ->mapWithKeys(fn ($slot) => [$slot => UploadedFile::fake()->image("{$slot}.jpg")])->all();

        $this->actingAs($driver, 'api')->post("/api/vtc/driver/rides/{$ride->uuid}/start", ['comment' => 'RAS', 'photos' => $photos()], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.status', 'in_progress');
        $this->actingAs($driver, 'api')->post("/api/vtc/driver/rides/{$ride->uuid}/complete", ['comment' => 'RAS', 'photos' => $photos()], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.status', 'completed');

        $this->assertEquals(10, $ride->media()->count());
    }
}
