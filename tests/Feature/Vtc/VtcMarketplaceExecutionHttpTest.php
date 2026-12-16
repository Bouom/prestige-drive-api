<?php

namespace Tests\Feature\Vtc;

use App\Models\DriverProfile;
use App\Models\LicenseType;
use App\Models\Ride;
use App\Models\TripType;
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
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Ticket 06: a validated driver goes online, claims scheduled rides under the
 * rules and runs the ride. Everything goes through HTTP; the clock is frozen.
 */
class VtcMarketplaceExecutionHttpTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/vtc/driver';

    private VtcCategory $berline;

    private VtcCategory $van;

    private VehicleBrand $mercedes;

    private VehicleBrand $tesla;

    private User $client;

    private User $admin;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Queue::fake();
        Storage::fake('public');
        config(['lcp.vtc.enabled' => true]);
        Carbon::setTestNow(Carbon::parse('2026-12-16 12:00:00'));

        $this->berline = VtcCategory::create(['code' => 'berline', 'name' => 'Berline', 'max_passengers' => 4, 'max_luggage' => 3]);
        $this->van = VtcCategory::create(['code' => 'van', 'name' => 'Van', 'max_passengers' => 7, 'max_luggage' => 6]);
        $this->mercedes = VehicleBrand::create(['name' => 'Mercedes-Benz', 'slug' => 'mercedes-benz', 'is_active' => true]);
        $this->tesla = VehicleBrand::create(['name' => 'Tesla', 'slug' => 'tesla', 'is_active' => true]);

        $clientType = UserType::firstOrCreate(['name' => 'client'], ['display_name' => 'Client', 'is_admin' => false]);
        $adminType = UserType::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'is_admin' => true]);
        $this->client = User::factory()->create([
            'user_type_id' => $clientType->id,
            'first_name' => 'Clementine', 'last_name' => 'Dupontel',
            'email' => 'clementine.dupontel@example.test', 'phone' => '+33699887766',
        ]);
        $this->admin = User::factory()->create(['user_type_id' => $adminType->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ------------------------------------------------------------ fixtures

    /**
     * An active driver with a validated vehicle already selected.
     *
     * @param  array{departments?: string[], brand?: VehicleBrand, seats?: int, categories?: VtcCategory[], vehicle_status?: string, select?: bool}  $o
     */
    private function driver(array $o = []): User
    {
        $n = ++$this->seq;
        $driverType = UserType::firstOrCreate(['name' => 'driver'], ['display_name' => 'Chauffeur', 'is_admin' => false, 'is_driver' => true]);
        $license = LicenseType::firstOrCreate(['code' => 'B'], ['name' => 'Permis B', 'is_active' => true]);
        $user = User::factory()->create(['user_type_id' => $driverType->id]);
        $profile = DriverProfile::create([
            'uuid' => (string) Str::uuid(), 'user_id' => $user->id, 'license_type_id' => $license->id,
            'license_number' => "LIC-{$n}", 'employment_type' => 'independent',
        ]);

        $provider = VtcProviderProfile::create([
            'provider_type' => 'independent', 'driver_profile_id' => $profile->id, 'status' => 'active',
            'activity_departments' => $o['departments'] ?? ['75', '92', '93', '94'],
        ]);
        $categories = $o['categories'] ?? [$this->berline];
        $provider->categories()->attach(collect($categories)->pluck('id')->all());

        $model = VehicleModel::create([
            'vehicle_brand_id' => ($o['brand'] ?? $this->mercedes)->id,
            'name' => "Modele {$n}", 'slug' => "modele-{$n}", 'is_active' => true,
        ]);
        $vehicle = Vehicle::create([
            'vehicle_model_id' => $model->id, 'license_plate' => "AA-{$n}00-AA", 'year' => 2022, 'color' => 'Noir',
            'fuel_type' => 'hybrid', 'transmission' => 'automatic', 'passenger_capacity' => $o['seats'] ?? 4, 'luggage_capacity' => 3,
            'vehicle_class' => 'business', 'current_driver_id' => $profile->id,
        ]);
        $vtcVehicle = VtcVehicleProfile::create([
            'vehicle_id' => $vehicle->id, 'vtc_provider_profile_id' => $provider->id, 'body_type' => 'berline',
            'status' => $o['vehicle_status'] ?? 'validated',
        ]);
        $vtcVehicle->categories()->attach(collect($categories)->pluck('id')->all());
        if ($o['select'] ?? true) {
            $provider->update(['selected_vtc_vehicle_profile_id' => $vtcVehicle->id]);
        }

        return $user;
    }

    private function provider(User $driver): VtcProviderProfile
    {
        return VtcProviderProfile::where('driver_profile_id', $driver->driverProfile->id)->firstOrFail();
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

    private function assignedTo(User $driver, Carbon $at, array $overrides = []): VtcRide
    {
        return $this->ride($at, array_merge(['status' => 'assigned', 'driver_id' => $driver->driverProfile->id], $overrides));
    }

    /** A confirmed LCP ride, 45 min long, Gare de Lyon to CDG. */
    private function lcpRide(Carbon $at, array $overrides = []): Ride
    {
        $trip = TripType::firstOrCreate(['name' => 'transfer'], ['display_name' => 'Transfert Simple', 'is_active' => true]);

        return Ride::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'booking_reference' => 'LCP-'.strtoupper(Str::random(6)),
            'customer_id' => $this->client->id,
            'trip_type_id' => $trip->id,
            'pickup_address' => 'Gare de Lyon, Paris', 'pickup_latitude' => 48.8443, 'pickup_longitude' => 2.3744,
            'dropoff_address' => 'Aéroport CDG', 'dropoff_latitude' => 49.0097, 'dropoff_longitude' => 2.5479,
            'scheduled_at' => $at, 'status' => 'confirmed', 'payment_status' => 'paid', 'payment_type' => 'full', 'payment_channel' => 'card',
            'base_price' => 120, 'total_price' => 120, 'final_price' => 120, 'driver_earnings' => 80, 'amount_paid' => 120,
            'passenger_count' => 2, 'has_luggage' => false, 'requires_child_seat' => false, 'is_round_trip' => false,
            'estimated_distance_km' => 30, 'estimated_duration_min' => 45, 'is_hidden_from_users' => false,
        ], $overrides));
    }

    private function as(User $user): static
    {
        return $this->actingAs($user, 'api');
    }

    private function offers(User $driver): array
    {
        return $this->as($driver)->getJson(self::BASE.'/marketplace')->assertOk()->json('data');
    }

    private function claim(User $driver, VtcRide $ride)
    {
        return $this->as($driver)->postJson(self::BASE."/marketplace/{$ride->uuid}/claim");
    }

    private function photos(): array
    {
        return collect(['main', 'front', 'rear', 'left', 'right'])
            ->mapWithKeys(fn ($slot) => [$slot => UploadedFile::fake()->image("{$slot}.jpg")])->all();
    }

    private function startRide(User $driver, VtcRide $ride, array $data = [])
    {
        return $this->as($driver)->post(self::BASE."/rides/{$ride->uuid}/start", $data + ['comment' => 'RAS', 'photos' => $this->photos()], ['Accept' => 'application/json']);
    }

    // ------------------------------------------------------------ going online

    public function test_driver_cannot_go_online_without_a_selected_vehicle(): void
    {
        $driver = $this->driver(['select' => false]);

        $this->as($driver)->patchJson(self::BASE.'/session', ['online' => true])->assertStatus(422);

        $this->as($driver)->getJson(self::BASE.'/session')->assertOk()->assertJsonPath('data.is_online', false);
    }

    public function test_driver_goes_online_with_a_validated_vehicle_and_back_offline(): void
    {
        $driver = $this->driver(['select' => false]);
        $vehicleId = $this->as($driver)->getJson(self::BASE.'/session')->json('data.vehicles.0.id');

        $this->as($driver)->patchJson(self::BASE.'/session', ['vehicle_id' => $vehicleId, 'online' => true])
            ->assertOk()
            ->assertJsonPath('data.is_online', true)
            ->assertJsonPath('data.selected_vehicle_id', $vehicleId);

        $this->as($driver)->patchJson(self::BASE.'/session', ['online' => false])
            ->assertOk()->assertJsonPath('data.is_online', false);
    }

    public function test_a_vehicle_that_is_not_validated_cannot_be_chosen_nor_listed(): void
    {
        $driver = $this->driver(['select' => false, 'vehicle_status' => 'pending_review']);

        $this->as($driver)->getJson(self::BASE.'/session')->assertOk()->assertJsonCount(0, 'data.vehicles');

        $pendingId = VtcVehicleProfile::firstOrFail()->uuid;
        $this->as($driver)->patchJson(self::BASE.'/session', ['vehicle_id' => $pendingId, 'online' => true])->assertStatus(422);
        $this->assertFalse($this->provider($driver)->fresh()->is_online);
    }

    public function test_driver_whose_selected_vehicle_was_unvalidated_cannot_go_online(): void
    {
        $driver = $this->driver();
        VtcVehicleProfile::query()->update(['status' => 'rejected']);

        $this->as($driver)->patchJson(self::BASE.'/session', ['online' => true])->assertStatus(422);
        $this->assertFalse($this->provider($driver)->fresh()->is_online);
    }

    public function test_driver_who_is_not_active_cannot_use_the_session(): void
    {
        $driver = $this->driver();
        $this->provider($driver)->update(['status' => 'under_review']);

        $this->as($driver)->patchJson(self::BASE.'/session', ['online' => true])->assertStatus(403);
    }

    public function test_unvalidated_vehicle_cannot_claim_a_ride(): void
    {
        $driver = $this->driver();
        VtcVehicleProfile::query()->update(['status' => 'rejected']);
        $ride = $this->ride(now()->addDays(2));

        $this->claim($driver, $ride)->assertStatus(409);
        $this->assertNull($ride->fresh()->driver_id);
    }

    // ------------------------------------------------------------ marketplace filters

    public function test_marketplace_only_offers_rides_of_the_drivers_categories(): void
    {
        $driver = $this->driver();
        $mine = $this->ride(now()->addDays(2));
        $this->ride(now()->addDays(2), ['vtc_category_id' => $this->van->id]);

        $offers = $this->offers($driver);

        $this->assertSame([$mine->uuid], array_column($offers, 'id'));
    }

    public function test_marketplace_follows_the_category_of_the_selected_vehicle(): void
    {
        // Authorised on both categories, but the vehicle of the day is a berline only.
        $driver = $this->driver(['categories' => [$this->berline]]);
        $this->provider($driver)->categories()->attach($this->van->id);
        $this->ride(now()->addDays(2), ['vtc_category_id' => $this->van->id]);

        $this->assertSame([], $this->offers($driver));
    }

    public function test_marketplace_hides_rides_that_exceed_the_vehicle_capacity(): void
    {
        $driver = $this->driver(['seats' => 4]);
        $fits = $this->ride(now()->addDays(2), ['passenger_count' => 4]);
        $this->ride(now()->addDays(2), ['passenger_count' => 5]);

        $this->assertSame([$fits->uuid], array_column($this->offers($driver), 'id'));
    }

    public function test_marketplace_respects_the_requested_brand(): void
    {
        $driver = $this->driver(['brand' => $this->mercedes]);
        $anyBrand = $this->ride(now()->addDays(2));
        $mercedes = $this->ride(now()->addDays(2), ['vehicle_brand_id' => $this->mercedes->id]);
        $this->ride(now()->addDays(2), ['vehicle_brand_id' => $this->tesla->id]);

        $this->assertEqualsCanonicalizing([$anyBrand->uuid, $mercedes->uuid], array_column($this->offers($driver), 'id'));
    }

    public function test_marketplace_respects_the_activity_zone(): void
    {
        $paris = $this->driver(['departments' => ['75']]);
        $marseille = $this->driver(['departments' => ['13']]);
        $parisRide = $this->ride(now()->addDays(2));
        $marseilleRide = $this->ride(now()->addDays(2), ['pickup_address' => 'Marseille', 'pickup_latitude' => 43.2965, 'pickup_longitude' => 5.3698]);

        $this->assertSame([$parisRide->uuid], array_column($this->offers($paris), 'id'));
        $this->assertSame([$marseilleRide->uuid], array_column($this->offers($marseille), 'id'));
    }

    public function test_marketplace_never_shows_the_client_identity(): void
    {
        $driver = $this->driver();
        $this->ride(now()->addDays(2), ['customer_notes' => 'Sonner deux fois', 'passenger_name' => 'Jean Passager', 'passenger_phone' => '+33611223344']);

        $body = $this->as($driver)->getJson(self::BASE.'/marketplace')->assertOk()->getContent();

        $this->assertStringNotContainsString('Clementine', $body);
        $this->assertStringNotContainsString('Dupontel', $body);
        $this->assertStringNotContainsString('clementine.dupontel@example.test', $body);
        $this->assertStringNotContainsString('+33699887766', $body);
        $this->assertStringNotContainsString('Jean Passager', $body);
        $this->assertStringNotContainsString('+33611223344', $body);
        $offer = json_decode($body, true)['data'][0];
        $this->assertEquals(40, $offer['driver_earnings']);
        $this->assertSame('Gare de Lyon, Paris', $offer['pickup_address']);
    }

    public function test_assigned_ride_hides_client_contact_until_the_details_window(): void
    {
        $driver = $this->driver();
        $ride = $this->ride(now()->addDays(3));
        $this->claim($driver, $ride)->assertOk();

        $mine = $this->as($driver)->getJson(self::BASE.'/rides')->assertOk()->getContent();

        $this->assertStringNotContainsString('clementine.dupontel@example.test', $mine);
        $this->assertStringNotContainsString('+33699887766', $mine);
    }

    // ------------------------------------------------------------ 11-day lock

    public function test_ride_eleven_days_ahead_is_locked_then_opens_at_ten_days(): void
    {
        $driver = $this->driver();
        $ride = $this->ride(now()->addDays(11));

        $offer = $this->offers($driver)[0];
        $this->assertTrue($offer['locked']);
        $this->assertFalse($offer['can_claim']);
        $this->assertSame('2026-12-17', Carbon::parse($offer['unlocks_at'])->format('Y-m-d'));
        $this->claim($driver, $ride)->assertStatus(409);

        // One day later the ride is 10 days away.
        Carbon::setTestNow(Carbon::parse('2026-12-17 08:00:00'));
        $offer = $this->offers($driver)[0];
        $this->assertFalse($offer['locked']);
        $this->assertTrue($offer['can_claim']);
        $this->claim($driver, $ride)->assertOk()->assertJsonPath('data.status', 'assigned');
    }

    public function test_ride_ten_days_ahead_is_open_at_once(): void
    {
        $driver = $this->driver();
        $ride = $this->ride(now()->addDays(10));

        $offer = $this->offers($driver)[0];
        $this->assertFalse($offer['locked']);
        $this->assertNull($offer['unlocks_at']);
        $this->claim($driver, $ride)->assertOk();
    }

    public function test_locked_ride_stays_closed_to_drivers_even_when_far_ahead(): void
    {
        $driver = $this->driver();
        $ride = $this->ride(now()->addDays(40));

        $this->claim($driver, $ride)->assertStatus(409);
        $this->assertNull($ride->fresh()->driver_id);
    }

    public function test_admin_can_assign_a_locked_ride(): void
    {
        $driver = $this->driver();
        $ride = $this->ride(now()->addDays(20));

        $this->as($this->admin)->postJson("/api/admin/vtc/rides/{$ride->uuid}/assign", ['provider_id' => $this->provider($driver)->uuid])
            ->assertOk()->assertJsonPath('data.status', 'assigned');
    }

    // ------------------------------------------------------------ competing claims

    public function test_when_two_drivers_claim_the_same_ride_exactly_one_wins(): void
    {
        $first = $this->driver();
        $second = $this->driver();
        $ride = $this->ride(now()->addDays(3));

        $statuses = [
            $this->claim($first, $ride)->getStatusCode(),
            $this->claim($second, $ride)->getStatusCode(),
        ];

        $this->assertSame([200, 409], $statuses);
        $this->assertSame($first->driverProfile->id, $ride->fresh()->driver_id);
        $this->assertSame('assigned', $ride->fresh()->status);
        $this->assertSame(1, $ride->statusHistory()->where('to_status', 'assigned')->count());
        $this->assertSame([], $this->offers($second));
        $this->as($second)->getJson(self::BASE.'/rides')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_claiming_twice_does_not_create_a_second_assignment(): void
    {
        $driver = $this->driver();
        $ride = $this->ride(now()->addDays(3));

        $this->claim($driver, $ride)->assertOk();
        $this->claim($driver, $ride)->assertStatus(409);
        $this->assertSame(1, $ride->statusHistory()->where('to_status', 'assigned')->count());
    }

    public function test_ride_on_hold_or_blocked_cannot_be_claimed(): void
    {
        $driver = $this->driver();
        $blocked = $this->ride(now()->addDays(3), ['is_blocked' => true]);

        $this->claim($driver, $blocked)->assertStatus(409);
        $this->assertSame([], $this->offers($driver));
    }

    // ------------------------------------------------------------ 2 h rule

    public function test_two_hour_gap_is_required_between_vtc_rides(): void
    {
        $driver = $this->driver();
        $at = now()->addDays(2)->setTime(9, 0);
        // 9:00 → 9:40 at La Défense.
        $this->assignedTo($driver, $at);

        $tooClose = $this->ride($at->copy()->setTime(11, 30)); // 1 h 50 after the end
        $enough = $this->ride($at->copy()->setTime(11, 45)); // 2 h 05 after the end

        $this->claim($driver, $tooClose)->assertStatus(409)->assertJsonPath('success', false);
        $this->claim($driver, $enough)->assertOk();
    }

    public function test_two_hour_gap_applies_before_an_existing_ride_too(): void
    {
        $driver = $this->driver();
        $at = now()->addDays(2)->setTime(14, 0);
        $this->assignedTo($driver, $at);

        // 11:30 → 12:10 at La Défense, then 14:00 pickup at Gare de Lyon: only 1 h 50.
        $before = $this->ride($at->copy()->setTime(11, 30));
        $this->claim($driver, $before)->assertStatus(409);
    }

    public function test_overlapping_ride_is_refused_even_from_the_same_place(): void
    {
        $driver = $this->driver();
        $at = now()->addDays(2)->setTime(9, 0);
        $this->assignedTo($driver, $at);

        $overlap = $this->ride($at->copy()->setTime(9, 20), ['pickup_latitude' => 48.8918, 'pickup_longitude' => 2.2384]);
        $this->claim($driver, $overlap)->assertStatus(409);
    }

    public function test_same_place_exception_allows_a_pickup_where_the_previous_ride_ended(): void
    {
        $driver = $this->driver();
        $at = now()->addDays(2)->setTime(9, 0);
        $this->assignedTo($driver, $at); // ends 9:40 at La Défense

        $samePlace = $this->ride($at->copy()->setTime(9, 45), ['pickup_latitude' => 48.8918, 'pickup_longitude' => 2.2384]);
        $this->claim($driver, $samePlace)->assertOk();
    }

    public function test_cancelled_rides_do_not_block_the_agenda(): void
    {
        $driver = $this->driver();
        $at = now()->addDays(2)->setTime(9, 0);
        $this->assignedTo($driver, $at, ['status' => 'cancelled_by_admin']);

        $this->claim($driver, $this->ride($at->copy()->setTime(9, 30)))->assertOk();
    }

    public function test_two_hour_rule_counts_an_lcp_ride_against_a_vtc_claim(): void
    {
        $driver = $this->driver();
        $at = now()->addDays(2)->setTime(9, 0);
        // LCP 9:00 → 9:45 at CDG.
        $this->lcpRide($at, ['driver_id' => $driver->driverProfile->id, 'status' => 'assigned']);

        $tooClose = $this->ride($at->copy()->setTime(11, 0)); // 1 h 15 after the end
        $enough = $this->ride($at->copy()->setTime(12, 0));

        $this->claim($driver, $tooClose)->assertStatus(409);
        $this->claim($driver, $enough)->assertOk();
    }

    public function test_same_place_exception_also_works_after_an_lcp_ride(): void
    {
        $driver = $this->driver();
        $at = now()->addDays(2)->setTime(9, 0);
        $this->lcpRide($at, ['driver_id' => $driver->driverProfile->id, 'status' => 'assigned']); // ends at CDG 9:45

        $fromCdg = $this->ride($at->copy()->setTime(10, 0), ['pickup_latitude' => 49.0097, 'pickup_longitude' => 2.5479, 'pickup_address' => 'Aéroport CDG']);
        $this->claim($driver, $fromCdg)->assertOk();
    }

    public function test_lcp_claim_is_refused_when_a_vtc_ride_is_within_two_hours(): void
    {
        $driver = $this->driver();
        $driver->driverProfile->update(['is_verified' => true, 'status' => 'approved']);
        $at = now()->addDays(2)->setTime(9, 0);
        $this->assignedTo($driver, $at); // ends 9:40 at La Défense

        // LCP ride 10:30 from Gare de Lyon: 50 minutes after the VTC ride ends.
        $lcp = $this->lcpRide($at->copy()->setTime(10, 30));

        $this->as($driver)->postJson("/api/rides/{$lcp->uuid}/claim")->assertStatus(409);
        $this->assertNull($lcp->fresh()->driver_id);
    }

    public function test_lcp_claim_with_two_hours_of_room_after_a_vtc_ride_goes_through(): void
    {
        $driver = $this->driver();
        $driver->driverProfile->update(['is_verified' => true, 'status' => 'approved']);
        $at = now()->addDays(2)->setTime(9, 0);
        $this->assignedTo($driver, $at);

        $lcp = $this->lcpRide($at->copy()->setTime(12, 0));

        $this->as($driver)->postJson("/api/rides/{$lcp->uuid}/claim")->assertOk();
    }

    public function test_admin_can_assign_against_the_two_hour_rule_across_services(): void
    {
        $driver = $this->driver();
        $at = now()->addDays(2)->setTime(9, 0);
        $this->lcpRide($at, ['driver_id' => $driver->driverProfile->id, 'status' => 'assigned']);
        $ride = $this->ride($at->copy()->setTime(10, 0));

        // The driver himself cannot, the admin can.
        $this->claim($driver, $ride)->assertStatus(409);
        $this->as($this->admin)->postJson("/api/admin/vtc/rides/{$ride->uuid}/assign", ['provider_id' => $this->provider($driver)->uuid])
            ->assertOk()->assertJsonPath('data.status', 'assigned');
        $this->assertSame($driver->driverProfile->id, $ride->fresh()->driver_id);
    }

    // ------------------------------------------------------------ withdrawal

    public function test_driver_withdrawal_returns_the_ride_to_the_marketplace_for_everyone(): void
    {
        $driver = $this->driver();
        $other = $this->driver();
        $ride = $this->ride(now()->addDays(3));
        $this->claim($driver, $ride)->assertOk();
        $this->assertSame([], $this->offers($other));

        $this->as($driver)->postJson(self::BASE."/rides/{$ride->uuid}/withdraw", ['reason' => 'Empêchement personnel'])->assertOk();

        $fresh = $ride->fresh();
        $this->assertSame('awaiting_driver', $fresh->status);
        $this->assertNull($fresh->driver_id);
        $this->assertNull($fresh->vehicle_id);
        $this->assertNull($fresh->details_sent_at);
        $this->assertSame([$ride->uuid], array_column($this->offers($other), 'id'));
        $this->claim($other, $ride)->assertOk();
        $this->as($driver)->getJson(self::BASE.'/rides')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_withdrawal_needs_a_reason(): void
    {
        $driver = $this->driver();
        $ride = $this->assignedTo($driver, now()->addDays(3));

        $this->as($driver)->postJson(self::BASE."/rides/{$ride->uuid}/withdraw", [])->assertStatus(422);
        $this->assertSame('assigned', $ride->fresh()->status);
    }

    public function test_driver_cannot_withdraw_from_a_started_ride_or_someone_elses(): void
    {
        $driver = $this->driver();
        $stranger = $this->driver();
        $started = $this->assignedTo($driver, now()->addHour(), ['status' => 'in_progress']);
        $upcoming = $this->assignedTo($driver, now()->addDays(3));

        $this->as($driver)->postJson(self::BASE."/rides/{$started->uuid}/withdraw", ['reason' => 'Trop tard pour ça'])->assertStatus(422);
        $this->as($stranger)->postJson(self::BASE."/rides/{$upcoming->uuid}/withdraw", ['reason' => 'Je ne suis pas le chauffeur'])->assertNotFound();
        $this->assertSame('in_progress', $started->fresh()->status);
        $this->assertSame($driver->driverProfile->id, $upcoming->fresh()->driver_id);
    }

    public function test_admin_withdrawal_puts_the_ride_back_on_the_marketplace(): void
    {
        $driver = $this->driver();
        $other = $this->driver();
        $ride = $this->assignedTo($driver, now()->addDays(3));

        $this->as($this->admin)->postJson("/api/admin/vtc/rides/{$ride->uuid}/withdraw", ['reason' => 'Réorganisation'])
            ->assertOk()->assertJsonPath('data.status', 'awaiting_driver');

        $this->assertSame([$ride->uuid], array_column($this->offers($other), 'id'));
    }

    // ------------------------------------------------------------ execution

    public function test_driver_runs_a_ride_end_to_end_with_five_photos_each_way(): void
    {
        $driver = $this->driver();
        $ride = $this->assignedTo($driver, now()->addHour());

        $this->as($driver)->postJson(self::BASE."/rides/{$ride->uuid}/en-route")->assertOk()->assertJsonPath('data.status', 'driver_en_route');
        $this->as($driver)->postJson(self::BASE."/rides/{$ride->uuid}/arrived")->assertOk()->assertJsonPath('data.status', 'arrived');

        $this->startRide($driver, $ride, ['comment' => 'Rayure ancienne sur la porte gauche'])
            ->assertOk()->assertJsonPath('data.status', 'in_progress');
        $this->as($driver)->post(self::BASE."/rides/{$ride->uuid}/complete", ['comment' => 'RAS', 'photos' => $this->photos()], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.status', 'completed');

        $fresh = $ride->fresh();
        $this->assertSame('Rayure ancienne sur la porte gauche', $fresh->start_comment);
        $this->assertSame('RAS', $fresh->end_comment);
        $this->assertNotNull($fresh->started_at);
        $this->assertNotNull($fresh->completed_at);

        foreach (['vtc_ride_start', 'vtc_ride_end'] as $collection) {
            $slots = $ride->media()->where('collection_name', $collection)->get()->map(fn ($m) => $m->metadata['slot'])->sort()->values()->all();
            $this->assertSame(['front', 'left', 'main', 'rear', 'right'], $slots, $collection);
        }
        $this->assertSame(10, $ride->media()->count());
    }

    public function test_start_refuses_a_missing_photo_or_a_missing_condition_note(): void
    {
        $driver = $this->driver();
        $ride = $this->assignedTo($driver, now()->addHour());

        $fourPhotos = $this->photos();
        unset($fourPhotos['rear']);
        $this->startRide($driver, $ride, ['photos' => $fourPhotos])->assertStatus(422)->assertJsonValidationErrors(['photos.rear']);
        $this->as($driver)->post(self::BASE."/rides/{$ride->uuid}/start", ['photos' => $this->photos()], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors(['comment']);
        $notAnImage = $this->photos();
        $notAnImage['main'] = UploadedFile::fake()->create('main.pdf', 10, 'application/pdf');
        $this->startRide($driver, $ride, ['photos' => $notAnImage])->assertStatus(422);

        $this->assertSame('assigned', $ride->fresh()->status);
        $this->assertSame(0, $ride->media()->count());
    }

    public function test_complete_refuses_a_missing_photo_and_keeps_the_ride_in_progress(): void
    {
        $driver = $this->driver();
        $ride = $this->assignedTo($driver, now()->addHour(), ['status' => 'in_progress']);

        $photos = $this->photos();
        unset($photos['left']);
        $this->as($driver)->post(self::BASE."/rides/{$ride->uuid}/complete", ['comment' => 'RAS', 'photos' => $photos], ['Accept' => 'application/json'])->assertStatus(422);

        $this->assertSame('in_progress', $ride->fresh()->status);
    }

    public function test_a_ride_cannot_be_finished_before_it_is_started(): void
    {
        $driver = $this->driver();
        $ride = $this->assignedTo($driver, now()->addHour());

        $this->as($driver)->post(self::BASE."/rides/{$ride->uuid}/complete", ['comment' => 'RAS', 'photos' => $this->photos()], ['Accept' => 'application/json'])
            ->assertStatus(422);
        $this->assertSame('assigned', $ride->fresh()->status);
    }

    public function test_a_ride_cannot_be_started_long_before_pickup(): void
    {
        $driver = $this->driver();
        $ride = $this->assignedTo($driver, now()->addDays(2));

        $this->startRide($driver, $ride)->assertStatus(422);
        $this->assertSame('assigned', $ride->fresh()->status);
    }

    public function test_only_the_assigned_driver_can_start_the_ride(): void
    {
        $driver = $this->driver();
        $stranger = $this->driver();
        $ride = $this->assignedTo($driver, now()->addHour());

        $this->startRide($stranger, $ride)->assertNotFound();
        $this->as($stranger)->postJson(self::BASE."/rides/{$ride->uuid}/en-route")->assertNotFound();
        $this->assertSame('assigned', $ride->fresh()->status);
    }

    // ------------------------------------------------------------ GPS deep-links

    public function test_assigned_ride_carries_the_navigation_deep_links_for_the_driver(): void
    {
        $driver = $this->driver();
        $ride = $this->assignedTo($driver, now()->addHour());

        $nav = $this->as($driver)->getJson(self::BASE.'/rides')->assertOk()->json('data.0.navigation');

        foreach (['pickup', 'dropoff'] as $point) {
            $this->assertEqualsCanonicalizing(['waze', 'google_maps', 'apple_maps', 'mappy'], array_keys($nav[$point]));
        }
        $this->assertSame('https://waze.com/ul?ll=48.8918,2.2384&navigate=yes', $nav['dropoff']['waze']);
        $this->assertStringContainsString('destination=48.8918,2.2384', $nav['dropoff']['google_maps']);
        $this->assertStringContainsString('daddr=48.8918,2.2384', $nav['dropoff']['apple_maps']);
        $this->assertStringStartsWith('https://', $nav['dropoff']['mappy']);
        $this->assertStringContainsString('ll=48.8443,2.3744', $nav['pickup']['waze']);

        $this->assertStringStartsWith('sms:', $nav['share']['sms']);
        $this->assertStringStartsWith('https://wa.me/?text=', $nav['share']['whatsapp']);
        $this->assertStringContainsString(rawurlencode($ride->booking_reference), $nav['share']['whatsapp']);
    }

    public function test_navigation_is_not_exposed_to_the_client(): void
    {
        $driver = $this->driver();
        $ride = $this->assignedTo($driver, now()->addHour());

        $this->as($this->client)->getJson("/api/vtc/rides/{$ride->uuid}")->assertOk()->assertJsonMissingPath('data.navigation');
    }
}
