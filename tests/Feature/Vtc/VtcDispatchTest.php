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
use App\Models\VtcDispatchOffer;
use App\Models\VtcProviderProfile;
use App\Models\VtcRide;
use App\Models\VtcVehicleProfile;
use App\Services\VtcDispatchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class VtcDispatchTest extends TestCase
{
    use RefreshDatabase;

    private VtcCategory $berline;

    private User $client;

    private VehicleModel $model;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config([
            'lcp.vtc.enabled' => true,
            'lcp.vtc.dispatch.offer_seconds' => 30,
            'lcp.vtc.dispatch.max_attempts' => 5,
            'lcp.vtc.dispatch.radii_km' => [5, 10, 20],
            'lcp.vtc.cancellation.late_fee' => 5.00,
            'lcp.vtc.cancellation.free_minutes_after_accept' => 2,
            'lcp.vtc.cancellation.no_show_wait_minutes_immediate' => 10,
        ]);

        $this->berline = VtcCategory::create(['code' => 'berline', 'name' => 'Berline', 'max_passengers' => 4, 'max_luggage' => 3]);
        $brand = VehicleBrand::create(['name' => 'Toyota', 'slug' => 'toyota', 'is_active' => true]);
        $this->model = VehicleModel::create(['vehicle_brand_id' => $brand->id, 'name' => 'Camry', 'slug' => 'camry', 'is_active' => true]);
        $clientType = UserType::firstOrCreate(['name' => 'client'], ['display_name' => 'Client', 'is_admin' => false]);
        $this->client = User::factory()->create(['user_type_id' => $clientType->id]);
    }

    /** An online Paris driver at the given position. */
    private function onlineDriver(float $lat, float $lng, string $plate): User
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
            'activity_departments' => ['75'],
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

        $provider->update([
            'selected_vtc_vehicle_profile_id' => $vtcVehicle->id, 'is_online' => true,
            'current_latitude' => $lat, 'current_longitude' => $lng, 'location_updated_at' => now(),
        ]);

        return $user;
    }

    private function immediateRide(): VtcRide
    {
        return VtcRide::create([
            'customer_id' => $this->client->id,
            'ride_type' => 'immediate',
            'vtc_category_id' => $this->berline->id,
            'pickup_address' => 'Châtelet, Paris', 'pickup_latitude' => 48.8584, 'pickup_longitude' => 2.3470,
            'dropoff_address' => 'Gare du Nord', 'dropoff_latitude' => 48.8809, 'dropoff_longitude' => 2.3553,
            'estimated_distance_km' => 4, 'estimated_duration_min' => 15,
            'scheduled_at' => now(), 'passenger_count' => 1,
            'fare' => 10, 'subtotal' => 10, 'taxes' => 2, 'final_price' => 12, 'platform_fee' => 4, 'driver_earnings' => 8,
            'pricing' => ['minimum_fare' => 10, 'tax_rate' => 20], 'payment_channel' => 'cash', 'status' => 'awaiting_driver',
        ]);
    }

    private function dispatch(): VtcDispatchService
    {
        return app(VtcDispatchService::class);
    }

    private function pendingOffer(VtcRide $ride): ?VtcDispatchOffer
    {
        return VtcDispatchOffer::where('vtc_ride_id', $ride->id)->whereNull('response')->first();
    }

    public function test_nearest_driver_gets_the_offer_then_the_next_one_after_a_refusal(): void
    {
        $near = $this->onlineDriver(48.8606, 2.3376, 'NE-001-AR');   // ~0.7 km
        $far = $this->onlineDriver(48.8738, 2.2950, 'FA-002-AR');    // ~4 km
        $ride = $this->immediateRide();

        $this->dispatch()->start($ride);
        $offer = $this->pendingOffer($ride);
        $this->assertEquals($near->driverProfile->id, $offer->provider->driver_profile_id);

        $this->actingAs($near, 'api')->postJson("/api/vtc/driver/offers/{$offer->uuid}/decline")->assertOk();

        $next = $this->pendingOffer($ride);
        $this->assertEquals($far->driverProfile->id, $next->provider->driver_profile_id);

        $this->actingAs($far, 'api')->getJson('/api/vtc/driver/offers')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($far, 'api')->postJson("/api/vtc/driver/offers/{$next->uuid}/accept")
            ->assertOk()->assertJsonPath('data.status', 'assigned');

        // Immediate ride: contacts go out at once.
        $this->assertNotNull($ride->fresh()->details_sent_at);
    }

    public function test_an_unanswered_offer_expires_and_moves_on(): void
    {
        $first = $this->onlineDriver(48.8606, 2.3376, 'NE-001-AR');
        $this->onlineDriver(48.8738, 2.2950, 'FA-002-AR');
        $ride = $this->immediateRide();
        $this->dispatch()->start($ride);
        $offer = $this->pendingOffer($ride);

        Carbon::setTestNow(now()->addSeconds(31));
        $this->dispatch()->tick();

        $this->assertEquals('expired', $offer->fresh()->response);
        $this->assertNotEquals($first->driverProfile->id, $this->pendingOffer($ride)->provider->driver_profile_id);

        $this->actingAs($first, 'api')->postJson("/api/vtc/driver/offers/{$offer->uuid}/accept")->assertStatus(409);
        Carbon::setTestNow();
    }

    public function test_nobody_available_publishes_the_ride_and_alerts(): void
    {
        $stale = $this->onlineDriver(48.8606, 2.3376, 'ST-001-AL');
        VtcProviderProfile::query()->update(['location_updated_at' => now()->subMinutes(10)]);
        $ride = $this->immediateRide();

        $this->dispatch()->start($ride);

        $ride->refresh();
        $this->assertEquals('published', $ride->dispatch_status);
        $this->assertNotNull($ride->published_to_marketplace_at);

        // Now on the marketplace for any driver in the zone.
        $offers = $this->actingAs($stale, 'api')->getJson('/api/vtc/driver/marketplace')->assertOk()->json('data');
        $this->assertEquals($ride->uuid, $offers[0]['id']);
    }

    public function test_immediate_cancellation_is_free_before_acceptance_then_costs_a_fee(): void
    {
        $driver = $this->onlineDriver(48.8606, 2.3376, 'NE-001-AR');
        $free = $this->immediateRide();
        $this->actingAs($this->client, 'api')->getJson("/api/vtc/rides/{$free->uuid}/cancellation-quote")->assertJsonPath('data.fee', 0);
        $this->actingAs($this->client, 'api')->postJson("/api/vtc/rides/{$free->uuid}/cancel")->assertOk();

        $paid = $this->immediateRide();
        $this->dispatch()->start($paid);
        $this->actingAs($driver, 'api')->postJson('/api/vtc/driver/offers/'.$this->pendingOffer($paid)->uuid.'/accept')->assertOk();

        Carbon::setTestNow(now()->addMinutes(3));
        $this->actingAs($this->client, 'api')->postJson("/api/vtc/rides/{$paid->uuid}/cancel")->assertOk()
            ->assertJsonPath('data.status', 'cancelled_by_client');
        $this->assertEquals(5.00, (float) $paid->fresh()->cancellation_fee);
        Carbon::setTestNow();
    }

    public function test_no_show_after_the_waiting_time_charges_the_minimum_fare(): void
    {
        $driver = $this->onlineDriver(48.8606, 2.3376, 'NE-001-AR');
        $ride = $this->immediateRide();
        $ride->update(['status' => 'assigned', 'driver_id' => $driver->driverProfile->id, 'accepted_at' => now()]);

        $this->actingAs($driver, 'api')->postJson("/api/vtc/driver/rides/{$ride->uuid}/arrived")->assertOk();
        $this->actingAs($driver, 'api')->postJson("/api/vtc/driver/rides/{$ride->uuid}/no-show", ['latitude' => 48.8584, 'longitude' => 2.3470])->assertStatus(422);

        Carbon::setTestNow(now()->addMinutes(11));
        $this->actingAs($driver, 'api')->postJson("/api/vtc/driver/rides/{$ride->uuid}/no-show", ['latitude' => 48.8584, 'longitude' => 2.3470])->assertOk()
            ->assertJsonPath('data.status', 'no_show');
        $this->assertEquals(12.00, (float) $ride->fresh()->cancellation_fee);
        Carbon::setTestNow();
    }
}
