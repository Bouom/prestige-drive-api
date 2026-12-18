<?php

namespace Tests\Feature\Vtc;

use App\Models\DriverLedgerEntry;
use App\Models\DriverProfile;
use App\Models\LicenseType;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Models\UserType;
use App\Models\Vehicle;
use App\Models\VehicleBrand;
use App\Models\VehicleModel;
use App\Models\VtcCategory;
use App\Models\VtcClientCharge;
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
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

/**
 * Ticket 08: mise à disposition, driver réclamations and bi-weekly payouts,
 * all through HTTP. Stripe is a fake HTTP client, the clock is frozen.
 */
class VtcMadClaimsPayoutsHttpTest extends TestCase
{
    use RefreshDatabase;

    private VtcCategory $van;

    private VtcCategory $berline;

    private User $client;

    private User $admin;

    private object $stripe;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Queue::fake();
        Storage::fake('public');
        Carbon::setTestNow(Carbon::parse('2026-12-16 12:00:00'));
        config([
            'lcp.vtc.enabled' => true, 'lcp.ride.commission_rate' => 33.33,
            'services.stripe.secret' => 'sk_test_fake', 'services.stripe.test_secret' => 'sk_test_fake',
        ]);

        $this->van = VtcCategory::create(['code' => 'van', 'name' => 'Van', 'max_passengers' => 6, 'max_luggage' => 7, 'allows_mise_a_disposition' => true]);
        $this->berline = VtcCategory::create(['code' => 'berline', 'name' => 'Berline', 'max_passengers' => 4, 'max_luggage' => 3, 'allows_mise_a_disposition' => false]);

        $clientType = UserType::firstOrCreate(['name' => 'client'], ['display_name' => 'Client', 'is_admin' => false]);
        $adminType = UserType::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'is_admin' => true]);
        $this->client = User::factory()->create([
            'user_type_id' => $clientType->id, 'email' => 'jean.client@example.test',
            'address' => '10 rue de Paris', 'postal_code' => '75001', 'city' => 'Paris', 'country' => 'France',
        ]);
        $this->admin = User::factory()->create(['user_type_id' => $adminType->id]);

        $this->fakeStripe();
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ------------------------------------------------------------ fixtures

    private function fakeStripe(): void
    {
        $state = $this->stripe = (object) ['intent_status' => 'succeeded', 'fail' => false, 'payment_status' => 'unpaid', 'requests' => []];

        ApiRequestor::setHttpClient(new class($state) implements ClientInterface
        {
            public function __construct(private object $state) {}

            public function request($method, $absUrl, $headers, $params, $hasFile)
            {
                $this->state->requests[] = [$method, $absUrl, $params, $headers];

                if (str_contains($absUrl, '/v1/payment_intents')) {
                    if ($this->state->fail) {
                        return [json_encode(['error' => ['type' => 'card_error', 'code' => 'card_declined', 'message' => 'Carte refusée']]), 402, []];
                    }

                    return [json_encode(['id' => 'pi_fake_'.count($this->state->requests), 'object' => 'payment_intent', 'status' => $this->state->intent_status]), 200, []];
                }
                if (str_contains($absUrl, '/v1/customers')) {
                    return [json_encode(['id' => 'cus_fake', 'object' => 'customer']), 200, []];
                }

                return [json_encode([
                    'id' => 'cs_test_fake_1', 'object' => 'checkout.session',
                    'url' => 'https://checkout.stripe.test/pay/cs_test_fake_1',
                    'payment_status' => $method === 'get' ? $this->state->payment_status : 'unpaid',
                ]), 200, []];
            }
        });
    }

    private function driver(array $o = []): array
    {
        $n = ++$this->seq;
        $driverType = UserType::firstOrCreate(['name' => 'driver'], ['display_name' => 'Chauffeur', 'is_admin' => false, 'is_driver' => true]);
        $license = LicenseType::firstOrCreate(['code' => 'B'], ['name' => 'Permis B', 'is_active' => true]);
        $user = User::factory()->create(['user_type_id' => $driverType->id]);
        $profile = DriverProfile::create([
            'uuid' => (string) Str::uuid(), 'user_id' => $user->id, 'license_type_id' => $license->id,
            'license_number' => "LIC-{$n}", 'employment_type' => 'independent', 'iban' => 'FR7630006000011234567890189',
        ]);
        $provider = VtcProviderProfile::create([
            'provider_type' => 'independent', 'driver_profile_id' => $profile->id, 'status' => 'active', 'activity_departments' => ['75', '94'],
        ]);
        $provider->categories()->attach([$this->van->id]);

        $brand = VehicleBrand::firstOrCreate(['slug' => 'mercedes-benz'], ['name' => 'Mercedes-Benz', 'is_active' => true]);
        $model = VehicleModel::create(['vehicle_brand_id' => $brand->id, 'name' => "Classe V {$n}", 'slug' => "classe-v-{$n}", 'is_active' => true]);
        $vehicle = Vehicle::create([
            'vehicle_model_id' => $model->id, 'license_plate' => "AA-{$n}00-AA", 'year' => 2022, 'color' => 'Noir',
            'fuel_type' => 'hybrid', 'transmission' => 'automatic', 'passenger_capacity' => 6, 'luggage_capacity' => 5,
            'vehicle_class' => 'business', 'current_driver_id' => $profile->id,
        ]);
        $vtcVehicle = VtcVehicleProfile::create(['vehicle_id' => $vehicle->id, 'vtc_provider_profile_id' => $provider->id, 'body_type' => 'van', 'status' => 'validated']);
        $vtcVehicle->categories()->attach([$this->van->id]);
        $provider->update(['selected_vtc_vehicle_profile_id' => $vtcVehicle->id]);

        return [$user, $profile];
    }

    private function ride(DriverProfile $driver, array $o = []): VtcRide
    {
        return VtcRide::create(array_merge([
            'customer_id' => $this->client->id, 'ride_type' => 'scheduled', 'vtc_category_id' => $this->van->id,
            'pickup_address' => 'Paris', 'pickup_latitude' => 48.8566, 'pickup_longitude' => 2.3522,
            'dropoff_address' => 'Orly', 'dropoff_latitude' => 48.7262, 'dropoff_longitude' => 2.3652,
            'estimated_distance_km' => 18, 'estimated_duration_min' => 30, 'scheduled_at' => now()->subDay(),
            'passenger_count' => 2, 'fare' => 75, 'subtotal' => 75, 'taxes' => 15, 'final_price' => 90,
            'platform_fee' => 30, 'driver_earnings' => 60,
            'pricing' => ['minimum_fare' => 10, 'tax_rate' => 20, 'platform_fee_rate' => 33.33],
            'payment_channel' => 'card', 'payment_status' => 'paid', 'status' => 'completed',
            'completed_at' => now()->subDay(), 'driver_id' => $driver->id,
        ], $o));
    }

    private function as(User $user): static
    {
        return $this->actingAs($user, 'api');
    }

    private function madPayload(array $o = []): array
    {
        return array_merge([
            'contact_name' => 'Jean Client', 'email' => $this->client->email, 'phone' => '+33 6 00 00 00 00',
            'vtc_category_id' => $this->van->uuid,
            'start_address' => '124 av de Paris, Villejuif', 'start_latitude' => 48.79, 'start_longitude' => 2.36,
            'start_at' => now()->addDays(20)->setTime(8, 0)->toIso8601String(),
            'passenger_count' => 4,
            'details' => '1. Réunion\n2. Déjeuner',
            'stops' => [
                ['address' => '40 rue Saint-Honoré, Paris', 'purpose' => 'Réunion', 'duration_minutes' => 180],
                ['address' => 'Aéroport CDG', 'purpose' => 'Retour', 'duration_minutes' => 0],
            ],
        ], $o);
    }

    private function quotedMad(float $price = 480): array
    {
        $mad = $this->postJson('/api/vtc/mad-requests', $this->madPayload())->assertOk()->json('data');
        $this->as($this->admin)->postJson("/api/admin/vtc/mad-requests/{$mad['id']}/quote", ['price' => $price])->assertOk();

        return $mad;
    }

    private function card(?User $user = null): void
    {
        PaymentMethod::create([
            'user_id' => ($user ?? $this->client)->id, 'gateway' => 'stripe', 'gateway_payment_method_id' => 'pm_fake',
            'type' => 'card', 'card_brand' => 'visa', 'card_last_four' => '4242', 'card_exp_month' => 12, 'card_exp_year' => 2030, 'is_default' => true,
        ]);
    }

    private function balance(DriverProfile $driver, ?string $service = null): float
    {
        return app(\App\Services\DriverLedgerService::class)->summaryFor($driver->fresh(), $service)['balance'];
    }

    // ============================================================ MAD

    public function test_mad_request_with_stops_is_quoted_and_accepted_into_a_bookable_card_ride(): void
    {
        $mad = $this->postJson('/api/vtc/mad-requests', $this->madPayload())->assertOk()
            ->assertJsonPath('data.status', 'new')
            ->assertJsonCount(2, 'data.stops')
            ->assertJsonPath('data.stops.1.is_final', true)
            ->assertJsonPath('data.stops.0.purpose', 'Réunion')
            ->json('data');
        $this->assertMatchesRegularExpression('/^MAD-\d{8}-[A-Z0-9]{5}$/', $mad['reference']);

        $this->as($this->admin)->getJson('/api/admin/vtc/mad-requests?status=new')->assertOk()->assertJsonPath('data.0.id', $mad['id']);
        $this->as($this->admin)->postJson("/api/admin/vtc/mad-requests/{$mad['id']}/quote", ['price' => 480, 'message' => 'Tout compris'])
            ->assertOk()->assertJsonPath('data.status', 'quoted')->assertJsonPath('data.quoted_price', 480);

        $this->as($this->client)->getJson('/api/vtc/mad-requests/mine')->assertOk()->assertJsonPath('data.0.status', 'quoted');

        $this->as($this->client)->postJson("/api/vtc/mad-requests/{$mad['id']}/accept", ['payment_channel' => 'card', 'accept_terms' => true])
            ->assertOk()->assertJsonPath('data.status', 'pending_payment')->assertJsonPath('data.ride_type', 'mad');
        $ride = VtcRide::where('ride_type', 'mad')->firstOrFail();
        $this->assertEquals(480.0, (float) $ride->final_price);
        $this->assertMatchesRegularExpression('/^VTC-\d{8}-[A-Z0-9]{5}$/', $ride->booking_reference);

        $this->as($this->client)->postJson("/api/vtc/rides/{$ride->uuid}/checkout", ['success_url' => 'https://app.test/ok', 'cancel_url' => 'https://app.test/ko'])
            ->assertOk()->assertJsonPath('data.checkout_url', 'https://checkout.stripe.test/pay/cs_test_fake_1');
        $this->assertSame(48000, $this->stripe->requests[0][2]['line_items'][0]['price_data']['unit_amount']);

        $this->stripe->payment_status = 'paid';
        $this->as($this->client)->getJson('/api/vtc/payments/verify?session_id=cs_test_fake_1')
            ->assertOk()->assertJsonPath('data.status', 'awaiting_driver');

        // The request now points at its ride.
        $this->as($this->client)->getJson("/api/vtc/mad-requests/{$mad['id']}")->assertOk()
            ->assertJsonPath('data.status', 'accepted')->assertJsonPath('data.ride.booking_reference', $ride->booking_reference);
    }

    public function test_mad_request_validation(): void
    {
        $this->postJson('/api/vtc/mad-requests', $this->madPayload(['stops' => []]))->assertStatus(422);
        $this->postJson('/api/vtc/mad-requests', $this->madPayload(['stops' => [['address' => 'X', 'purpose' => '']]]))->assertStatus(422);
        $this->postJson('/api/vtc/mad-requests', $this->madPayload(['phone' => '']))->assertStatus(422);
        $this->postJson('/api/vtc/mad-requests', $this->madPayload(['start_at' => now()->subDay()->toIso8601String()]))->assertStatus(422);
        // A range that does not offer mise à disposition, and too many passengers.
        $this->postJson('/api/vtc/mad-requests', $this->madPayload(['vtc_category_id' => $this->berline->uuid]))->assertStatus(422);
        $this->postJson('/api/vtc/mad-requests', $this->madPayload(['passenger_count' => 9]))->assertStatus(422);
        $this->assertDatabaseCount('vtc_mad_requests', 0);
    }

    public function test_mad_quote_rules(): void
    {
        $mad = $this->postJson('/api/vtc/mad-requests', $this->madPayload())->assertOk()->json('data');

        // Only an admin quotes; a quote is needed before accepting.
        $this->as($this->client)->postJson("/api/admin/vtc/mad-requests/{$mad['id']}/quote", ['price' => 100])->assertStatus(403);
        $this->as($this->client)->postJson("/api/vtc/mad-requests/{$mad['id']}/accept", ['payment_channel' => 'cash', 'accept_terms' => true])->assertStatus(422);

        $this->as($this->admin)->postJson("/api/admin/vtc/mad-requests/{$mad['id']}/quote", ['price' => 480])->assertOk();

        // Another account (other e-mail) cannot take the quote.
        $stranger = User::factory()->create(['user_type_id' => $this->client->user_type_id]);
        $this->as($stranger)->postJson("/api/vtc/mad-requests/{$mad['id']}/accept", ['payment_channel' => 'cash', 'accept_terms' => true])->assertStatus(403);

        // Terms must be accepted.
        $this->as($this->client)->postJson("/api/vtc/mad-requests/{$mad['id']}/accept", ['payment_channel' => 'cash'])->assertStatus(422);

        // The quote expires after the configured validity (7 days).
        $this->travel(8)->days();
        $this->as($this->client)->postJson("/api/vtc/mad-requests/{$mad['id']}/accept", ['payment_channel' => 'cash', 'accept_terms' => true])
            ->assertStatus(422);
        $this->assertDatabaseCount('vtc_rides', 0);
    }

    public function test_mad_quote_can_be_accepted_once_only_and_declined_or_cancelled(): void
    {
        $mad = $this->quotedMad();
        $this->as($this->client)->postJson("/api/vtc/mad-requests/{$mad['id']}/accept", ['payment_channel' => 'cash', 'accept_terms' => true])->assertOk();
        $this->as($this->client)->postJson("/api/vtc/mad-requests/{$mad['id']}/accept", ['payment_channel' => 'cash', 'accept_terms' => true])->assertStatus(422);
        $this->assertSame(1, VtcRide::count());
        // An accepted request is no longer cancellable as a request.
        $this->as($this->client)->postJson("/api/vtc/mad-requests/{$mad['id']}/cancel")->assertStatus(422);

        $other = $this->postJson('/api/vtc/mad-requests', $this->madPayload())->assertOk()->json('data');
        $this->as($this->admin)->postJson("/api/admin/vtc/mad-requests/{$other['id']}/decline", ['reason' => 'Pas de van ce jour-là'])
            ->assertOk()->assertJsonPath('data.status', 'declined');
        $this->as($this->admin)->postJson("/api/admin/vtc/mad-requests/{$other['id']}/quote", ['price' => 300])->assertStatus(422);

        $third = $this->postJson('/api/vtc/mad-requests', $this->madPayload())->assertOk()->json('data');
        $this->as($this->client)->postJson("/api/vtc/mad-requests/{$third['id']}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
    }

    public function test_cash_mad_acceptance_needs_a_card_on_file_when_enforced(): void
    {
        config(['lcp.vtc.require_card_on_file' => true]);
        $mad = $this->quotedMad();

        $this->as($this->client)->postJson("/api/vtc/mad-requests/{$mad['id']}/accept", ['payment_channel' => 'cash', 'accept_terms' => true])
            ->assertStatus(422)->assertJsonPath('data.code', 'card_required');
        $this->assertDatabaseCount('vtc_rides', 0);

        $this->card();
        $this->as($this->client)->postJson("/api/vtc/mad-requests/{$mad['id']}/accept", ['payment_channel' => 'cash', 'accept_terms' => true])
            ->assertOk()->assertJsonPath('data.status', 'awaiting_driver');
    }

    public function test_locked_mad_ride_is_visible_to_drivers_but_requestable_only_by_reference(): void
    {
        [$driverUser] = $this->driver();
        [$other] = $this->driver();
        $mad = $this->quotedMad();
        $ride = null;
        $this->as($this->client)->postJson("/api/vtc/mad-requests/{$mad['id']}/accept", ['payment_channel' => 'cash', 'accept_terms' => true])->assertOk();
        $ride = VtcRide::where('ride_type', 'mad')->firstOrFail();

        $offer = collect($this->as($driverUser)->getJson('/api/vtc/driver/marketplace')->assertOk()->json('data'))
            ->first(fn ($o) => $o['is_mad'] ?? false);
        $this->assertNotNull($offer, 'MAD ride must be listed');
        $this->assertTrue($offer['locked']);
        $this->assertFalse($offer['can_claim']);
        $this->assertStringContainsString($ride->booking_reference, json_encode($offer['reasons']));
        // No client identity before assignment.
        $this->assertStringNotContainsString($this->client->email, json_encode($offer));

        $this->as($driverUser)->postJson("/api/vtc/driver/marketplace/{$ride->uuid}/claim")->assertStatus(409);
        $this->assertNull($ride->fresh()->driver_id);

        $this->as($driverUser)->postJson("/api/vtc/driver/marketplace/{$ride->uuid}/request", ['message' => 'Disponible'])->assertOk();
        $this->as($driverUser)->postJson("/api/vtc/driver/marketplace/{$ride->uuid}/request", ['message' => 'Disponible'])->assertOk();
        $this->assertDatabaseCount('vtc_mad_driver_requests', 1);

        $again = collect($this->as($driverUser)->getJson('/api/vtc/driver/marketplace')->json('data'))->first(fn ($o) => $o['is_mad'] ?? false);
        $this->assertTrue($again['requested']);

        // The admin sees who asked and assigns.
        $this->as($this->admin)->getJson("/api/admin/vtc/mad-requests/{$mad['id']}")->assertOk()->assertJsonCount(1, 'data.driver_requests');
        $provider = VtcProviderProfile::where('driver_profile_id', $driverUser->driverProfile->id)->firstOrFail();
        $this->as($this->admin)->postJson("/api/admin/vtc/rides/{$ride->uuid}/assign", ['provider_id' => $provider->uuid])->assertOk();
        $this->assertSame($driverUser->driverProfile->id, $ride->fresh()->driver_id);

        // Once assigned nobody can ask for it any more.
        $this->as($other)->postJson("/api/vtc/driver/marketplace/{$ride->uuid}/request")->assertStatus(422);
    }

    public function test_requesting_a_scheduled_ride_as_a_mad_is_refused(): void
    {
        [$driverUser, $profile] = $this->driver();
        $ride = $this->ride($profile, ['status' => 'awaiting_driver', 'driver_id' => null, 'scheduled_at' => now()->addDays(3)]);

        $this->as($driverUser)->postJson("/api/vtc/driver/marketplace/{$ride->uuid}/request")->assertStatus(422);
    }

    // ============================================================ Claims

    private function photos(int $n): array
    {
        return array_map(fn ($i) => UploadedFile::fake()->image("p{$i}.jpg"), range(1, $n));
    }

    private function fileClaim(User $driverUser, VtcRide $ride, array $o = [])
    {
        return $this->as($driverUser)->post("/api/vtc/driver/rides/{$ride->uuid}/claims", array_merge([
            'type' => 'damage', 'description' => 'Siège arrière taché par le client.', 'amount_claimed' => 120,
            'photos' => $this->photos(2),
        ], $o), ['Accept' => 'application/json']);
    }

    public function test_driver_files_a_claim_with_photos_and_admin_sees_it(): void
    {
        [$driverUser, $profile] = $this->driver();
        $ride = $this->ride($profile);

        $id = $this->fileClaim($driverUser, $ride)->assertOk()->assertJsonPath('data.status', 'submitted')->json('data.id');
        $this->assertCount(2, Storage::disk('public')->allFiles());

        $this->as($driverUser)->getJson('/api/vtc/driver/claims')->assertOk()
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.amount_claimed', 120);

        $this->as($this->admin)->getJson('/api/admin/vtc/claims?status=submitted')->assertOk()
            ->assertJsonPath('data.0.id', $id)->assertJsonCount(2, 'data.0.photos')
            ->assertJsonPath('data.0.ride.booking_reference', $ride->booking_reference);
        $this->as($driverUser)->getJson('/api/admin/vtc/claims')->assertStatus(403);
    }

    public function test_claim_rules(): void
    {
        [$driverUser, $profile] = $this->driver();
        [$otherUser] = $this->driver();
        $ride = $this->ride($profile);

        // Only the ride's own driver.
        $this->fileClaim($otherUser, $ride)->assertStatus(404);
        // Photos capped at five, description required, type from the list.
        $this->fileClaim($driverUser, $ride, ['photos' => $this->photos(6)])->assertStatus(422);
        $this->fileClaim($driverUser, $ride, ['description' => 'court'])->assertStatus(422);
        $this->fileClaim($driverUser, $ride, ['type' => 'nonsense'])->assertStatus(422);
        // Only a finished ride, within 30 days.
        $running = $this->ride($profile, ['status' => 'in_progress', 'completed_at' => null]);
        $this->fileClaim($driverUser, $running)->assertStatus(422);
        $old = $this->ride($profile, ['completed_at' => now()->subDays(31)]);
        $this->fileClaim($driverUser, $old)->assertStatus(422);
        $this->assertDatabaseCount('vtc_driver_claims', 0);
    }

    public function test_accepted_claim_compensates_the_driver_and_charges_the_clients_saved_card(): void
    {
        [$driverUser, $profile] = $this->driver();
        $this->card();
        $ride = $this->ride($profile, ['payment_channel' => 'cash']);
        $id = $this->fileClaim($driverUser, $ride)->assertOk()->json('data.id');

        $this->as($this->admin)->postJson("/api/admin/vtc/claims/{$id}/decide", ['decision' => 'accept', 'amount' => 100, 'charge_client' => true])->assertOk();

        $this->assertSame(100.0, $this->balance($profile, 'vtc'));
        $this->assertSame(0.0, $this->balance($profile, 'lcp'));
        $this->as($driverUser)->getJson('/api/vtc/driver/claims')->assertJsonPath('data.0.status', 'accepted')->assertJsonPath('data.0.amount_granted', 100);
        // Never charged automatically.
        $charge = VtcClientCharge::firstOrFail();
        $this->assertSame('pending', $charge->status);
        $this->assertEmpty($this->stripe->requests);

        $this->as($this->admin)->postJson("/api/admin/vtc/client-charges/{$charge->uuid}/charge")->assertOk()->assertJsonPath('data.status', 'charged');
        $intent = collect($this->stripe->requests)->first(fn ($r) => str_ends_with($r[1], '/v1/payment_intents'));
        $this->assertSame(10000, $intent[2]['amount']);
        $this->assertSame('pm_fake', $intent[2]['payment_method']);
        $this->assertTrue((bool) $intent[2]['off_session']);
        $this->assertDatabaseHas('payments', ['user_id' => $this->client->id, 'status' => 'succeeded', 'amount' => 100]);

        // Charging twice is refused.
        $this->as($this->admin)->postJson("/api/admin/vtc/client-charges/{$charge->uuid}/charge")->assertStatus(422);
        // A driver cannot decide claims.
        $this->as($driverUser)->postJson("/api/admin/vtc/claims/{$id}/decide", ['decision' => 'reject', 'response' => 'non'])->assertStatus(403);
    }

    public function test_claim_accepted_without_client_charge_only_pays_the_driver(): void
    {
        [$driverUser, $profile] = $this->driver();
        $id = $this->fileClaim($driverUser, $this->ride($profile))->assertOk()->json('data.id');

        $this->as($this->admin)->postJson("/api/admin/vtc/claims/{$id}/decide", ['decision' => 'accept', 'amount' => 40])->assertOk();

        $this->assertSame(40.0, $this->balance($profile, 'vtc'));
        $this->assertDatabaseCount('vtc_client_charges', 0);
    }

    public function test_client_charge_failure_then_manual_settlement(): void
    {
        [$driverUser, $profile] = $this->driver();
        $ride = $this->ride($profile);
        $id = $this->fileClaim($driverUser, $ride)->assertOk()->json('data.id');
        $this->as($this->admin)->postJson("/api/admin/vtc/claims/{$id}/decide", ['decision' => 'accept', 'amount' => 100, 'charge_client' => true])->assertOk();
        $charge = VtcClientCharge::firstOrFail();

        // No card: told to settle manually.
        $this->as($this->admin)->postJson("/api/admin/vtc/client-charges/{$charge->uuid}/charge")->assertStatus(422);

        $this->card();
        $this->stripe->fail = true;
        $this->as($this->admin)->postJson("/api/admin/vtc/client-charges/{$charge->uuid}/charge")->assertStatus(422);
        $this->assertSame('failed', $charge->fresh()->status);

        $this->stripe->fail = false;
        $this->as($this->admin)->postJson("/api/admin/vtc/client-charges/{$charge->uuid}/charge")->assertOk()->assertJsonPath('data.status', 'charged');

        $this->as($this->admin)->getJson('/api/admin/vtc/client-charges?status=charged')->assertOk()->assertJsonPath('data.0.amount', 100);
        // The driver's compensation is unaffected by the client-side outcome.
        $this->assertSame(100.0, $this->balance($profile, 'vtc'));
    }

    public function test_rejected_claim_pays_nothing_and_cannot_be_decided_twice(): void
    {
        [$driverUser, $profile] = $this->driver();
        $id = $this->fileClaim($driverUser, $this->ride($profile))->assertOk()->json('data.id');

        // A rejection must be explained.
        $this->as($this->admin)->postJson("/api/admin/vtc/claims/{$id}/decide", ['decision' => 'reject'])->assertStatus(422);
        $this->as($this->admin)->postJson("/api/admin/vtc/claims/{$id}/decide", ['decision' => 'reject', 'response' => 'Aucune preuve.'])->assertOk();

        $this->as($driverUser)->getJson('/api/vtc/driver/claims')->assertJsonPath('data.0.status', 'rejected')->assertJsonPath('data.0.admin_response', 'Aucune preuve.');
        $this->assertSame(0.0, $this->balance($profile));
        $this->assertDatabaseCount('vtc_client_charges', 0);
        $this->as($this->admin)->postJson("/api/admin/vtc/claims/{$id}/decide", ['decision' => 'accept', 'amount' => 50])->assertStatus(422);
        $this->assertSame(0.0, $this->balance($profile));
    }

    public function test_two_accepted_claims_on_one_ride_each_compensate_the_driver(): void
    {
        [$driverUser, $profile] = $this->driver();
        $ride = $this->ride($profile);
        $a = $this->fileClaim($driverUser, $ride)->assertOk()->json('data.id');
        $b = $this->fileClaim($driverUser, $ride, ['type' => 'unpaid_cash'])->assertOk()->json('data.id');

        $this->as($this->admin)->postJson("/api/admin/vtc/claims/{$a}/decide", ['decision' => 'accept', 'amount' => 100])->assertOk();
        $this->as($this->admin)->postJson("/api/admin/vtc/claims/{$b}/decide", ['decision' => 'accept', 'amount' => 30])->assertOk();

        $this->assertSame(130.0, $this->balance($profile, 'vtc'));
    }

    // ============================================================ Payouts

    public function test_payout_batch_nets_card_cash_and_accepted_claims_then_clears_balances(): void
    {
        [$driverUser, $profile] = $this->driver();
        $ledger = app(\App\Services\DriverLedgerService::class);
        $acc = app(\App\Services\VtcAccountingService::class);

        // LCP income: +50 (unchanged row, service_line lcp by default).
        $ledger->recordManual($profile, 'payout_due', 50, $this->admin);
        // VTC: card ride +60, cash ride +60 -90 = -30, accepted claim +100.
        $acc->recordCompletion($this->ride($profile));
        $acc->recordCompletion($this->ride($profile, ['payment_channel' => 'cash']));
        $claimId = $this->fileClaim($driverUser, $this->ride($profile))->assertOk()->json('data.id');
        $this->as($this->admin)->postJson("/api/admin/vtc/claims/{$claimId}/decide", ['decision' => 'accept', 'amount' => 100])->assertOk();

        $batch = $this->as($this->admin)->postJson('/api/admin/payout-batches')->assertOk()
            ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.total_lcp', 50)->assertJsonPath('data.total_vtc', 130)->assertJsonPath('data.total', 180)
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.iban', 'FR7630006000011234567890189')
            ->json('data');

        // Only one open batch at a time; only accounting steps in order.
        $this->as($this->admin)->postJson('/api/admin/payout-batches')->assertStatus(422);
        $this->as($this->admin)->postJson("/api/admin/payout-batches/{$batch['id']}/pay")->assertStatus(422);
        $this->as($driverUser)->postJson("/api/admin/payout-batches/{$batch['id']}/validate")->assertStatus(403);

        $this->as($this->admin)->postJson("/api/admin/payout-batches/{$batch['id']}/validate")->assertOk()->assertJsonPath('data.status', 'validated');
        $this->as($this->admin)->postJson("/api/admin/payout-batches/{$batch['id']}/validate")->assertStatus(422);
        $this->assertSame(180.0, $this->balance($profile));

        $itemId = $this->as($this->admin)->getJson("/api/admin/payout-batches/{$batch['id']}")->json('data.items.0.id');
        $this->as($this->admin)->postJson("/api/admin/payout-batches/{$batch['id']}/pay", ['references' => [$itemId => 'VIR-2026-12-A']])->assertOk()
            ->assertJsonPath('data.status', 'paid')->assertJsonPath('data.items.0.status', 'paid')->assertJsonPath('data.items.0.external_reference', 'VIR-2026-12-A');

        $this->assertSame(0.0, $this->balance($profile));
        $this->assertSame(0.0, $this->balance($profile, 'lcp'));
        $this->assertSame(0.0, $this->balance($profile, 'vtc'));
        $this->as($this->admin)->postJson("/api/admin/payout-batches/{$batch['id']}/pay")->assertStatus(422);
        $this->as($this->admin)->postJson("/api/admin/payout-batches/{$batch['id']}/cancel")->assertStatus(422);

        // Nothing left to pay: the next batch is empty.
        $this->as($this->admin)->postJson('/api/admin/payout-batches')->assertOk()->assertJsonPath('data.total', 0)->assertJsonCount(0, 'data.items');
    }

    public function test_payout_only_lists_what_lcp_owes_and_draft_can_be_cancelled(): void
    {
        [, $owing] = $this->driver();
        [, $owed] = $this->driver();
        $acc = app(\App\Services\VtcAccountingService::class);
        // Cash ride only: this driver owes LCP 30.
        $acc->recordCompletion($this->ride($owing, ['payment_channel' => 'cash']));
        $acc->recordCompletion($this->ride($owed));

        $batch = $this->as($this->admin)->postJson('/api/admin/payout-batches')->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.total', 60)->json('data');

        $this->as($this->admin)->postJson("/api/admin/payout-batches/{$batch['id']}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(-30.0, $this->balance($owing));
        $this->assertSame(60.0, $this->balance($owed));

        // After cancelling a new batch can be generated; listing shows both.
        $this->as($this->admin)->postJson('/api/admin/payout-batches')->assertOk()->assertJsonPath('data.total', 60);
        $this->as($this->admin)->getJson('/api/admin/payout-batches')->assertOk()->assertJsonCount(2, 'data.batches');
    }

    public function test_payout_nets_a_negative_lcp_balance_against_vtc_income(): void
    {
        [, $profile] = $this->driver();
        $ledger = app(\App\Services\DriverLedgerService::class);
        $ledger->recordManual($profile, 'driver_debit', 0.01, $this->admin); // positive noise row on lcp
        $ledger->recordManual($profile, 'cash_collected', 40, $this->admin);  // LCP: driver owes ~40
        app(\App\Services\VtcAccountingService::class)->recordCompletion($this->ride($profile));  // VTC +60

        $batch = $this->as($this->admin)->postJson('/api/admin/payout-batches')->assertOk()->json('data');
        $this->assertEqualsWithDelta(20.01, $batch['total'], 0.001);
        $this->assertEqualsWithDelta(-39.99, $batch['total_lcp'], 0.001);
        $this->assertEquals(60.0, $batch['total_vtc']);

        $this->as($this->admin)->postJson("/api/admin/payout-batches/{$batch['id']}/validate")->assertOk();
        $this->as($this->admin)->postJson("/api/admin/payout-batches/{$batch['id']}/pay")->assertOk();
        $this->assertSame(0.0, $this->balance($profile));
    }

    // ============================================================ One ledger

    public function test_one_driver_account_splits_lcp_and_vtc_income_and_leaves_lcp_rows_untouched(): void
    {
        [$driverUser, $profile] = $this->driver();
        $ledger = app(\App\Services\DriverLedgerService::class);
        $ledger->recordManual($profile, 'payout_due', 50, $this->admin);
        $lcpRow = DriverLedgerEntry::firstOrFail();
        $before = $lcpRow->only(['amount', 'type', 'service_line', 'vtc_ride_id', 'ride_id', 'status']);
        $this->assertSame('lcp', $lcpRow->service_line);

        app(\App\Services\VtcAccountingService::class)->recordCompletion($this->ride($profile));

        $this->as($driverUser)->getJson('/api/vtc/driver/earnings')->assertOk()
            ->assertJsonPath('data.lcp.balance', 50)->assertJsonPath('data.vtc.balance', 60)->assertJsonPath('data.total.balance', 110)
            ->assertJsonPath('data.vtc_entries.0.type', 'payout_due');

        // The LCP account endpoint is one account: total includes both lines.
        $this->as($driverUser)->getJson("/api/drivers/{$driverUser->uuid}/ledger")->assertOk()
            ->assertJsonPath('data.summary.balance', 110)
            ->assertJsonCount(2, 'data.entries.data');
        $this->as($this->admin)->getJson("/api/admin/driver-ledger/{$driverUser->uuid}")->assertOk()
            ->assertJsonPath('data.summary.balance', 110);

        // Filterable per service for the LCP / VTC / Total tabs.
        $this->as($this->admin)->getJson("/api/admin/driver-ledger/{$driverUser->uuid}?service_line=vtc")->assertOk()
            ->assertJsonPath('data.summary.balance', 60)->assertJsonCount(1, 'data.entries.data')
            ->assertJsonPath('data.entries.data.0.service_line', 'vtc');
        $this->as($driverUser)->getJson("/api/drivers/{$driverUser->uuid}/ledger?service_line=lcp")->assertOk()
            ->assertJsonPath('data.summary.balance', 50)->assertJsonCount(1, 'data.entries.data');

        $this->assertSame($before, $lcpRow->fresh()->only(['amount', 'type', 'service_line', 'vtc_ride_id', 'ride_id', 'status']));
    }

    public function test_payment_tiles_count_the_vtc_rides_behind_a_balance(): void
    {
        [, $profile] = $this->driver();
        app(\App\Services\VtcAccountingService::class)->recordCompletion($this->ride($profile));
        app(\App\Services\VtcAccountingService::class)->recordCompletion($this->ride($profile, ['completed_at' => now()->subHours(5)]));

        // Two completed VTC rides sit behind this balance, not zero (the count used to read LCP ride ids only).
        $this->as($this->admin)->getJson('/api/admin/payments/drivers/to-pay')->assertOk()
            ->assertJsonFragment(['ride_count' => 2]);
    }

    // ------------------------------------------------ review fixes

    public function test_mad_acceptance_needs_the_full_postal_address_like_any_booking(): void
    {
        $this->client->update(['address' => null, 'postal_code' => null]);
        $mad = $this->quotedMad();

        $this->as($this->client)->postJson("/api/vtc/mad-requests/{$mad['id']}/accept", ['payment_channel' => 'cash', 'accept_terms' => true])
            ->assertStatus(422)->assertJsonPath('data.code', 'address_required');
        $this->assertSame(0, VtcRide::where('ride_type', 'mad')->count());
    }

    public function test_a_client_charge_goes_to_stripe_with_an_idempotency_key_and_a_fresh_one_after_a_failure(): void
    {
        [$driverUser, $profile] = $this->driver();
        $this->card();
        $ride = $this->ride($profile, ['payment_channel' => 'cash']);
        $id = $this->fileClaim($driverUser, $ride)->assertOk()->json('data.id');
        $this->as($this->admin)->postJson("/api/admin/vtc/claims/{$id}/decide", ['decision' => 'accept', 'amount' => 100, 'charge_client' => true])->assertOk();
        $charge = VtcClientCharge::firstOrFail();

        $keys = fn () => collect($this->stripe->requests)
            ->filter(fn ($r) => str_ends_with($r[1], '/v1/payment_intents'))
            ->map(fn ($r) => collect($r[3])->first(fn ($h) => str_starts_with(strtolower($h), 'idempotency-key:')))
            ->values();

        $this->stripe->fail = true;
        $this->as($this->admin)->postJson("/api/admin/vtc/client-charges/{$charge->uuid}/charge")->assertStatus(422);
        $this->stripe->fail = false;
        Carbon::setTestNow(now()->addMinutes(5));
        $this->as($this->admin)->postJson("/api/admin/vtc/client-charges/{$charge->uuid}/charge")->assertOk();

        $sent = $keys();
        $this->assertCount(2, $sent);
        foreach ($sent as $header) {
            $this->assertStringContainsString("vtc-charge-{$charge->id}", (string) $header);
        }
        // A retry after a declined card must not replay the declined attempt.
        $this->assertNotSame($sent[0], $sent[1]);
    }
}
