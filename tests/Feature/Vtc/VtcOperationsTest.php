<?php

namespace Tests\Feature\Vtc;

use App\Models\DriverLedgerEntry;
use App\Models\DriverProfile;
use App\Models\LicenseType;
use App\Models\PayoutBatch;
use App\Models\User;
use App\Models\UserType;
use App\Models\VtcCategory;
use App\Models\VtcClientCharge;
use App\Models\VtcDriverClaim;
use App\Models\VtcMadRequest;
use App\Models\VtcProviderProfile;
use App\Models\VtcRide;
use App\Services\DriverLedgerService;
use App\Services\VtcAccountingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class VtcOperationsTest extends TestCase
{
    use RefreshDatabase;

    private VtcCategory $van;

    private User $client;

    private User $admin;

    private User $driverUser;

    private DriverProfile $driver;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['lcp.vtc.enabled' => true, 'lcp.ride.commission_rate' => 33.33]);

        $this->van = VtcCategory::create([
            'code' => 'van', 'name' => 'Van', 'max_passengers' => 6, 'max_luggage' => 7, 'allows_mise_a_disposition' => true,
        ]);

        $clientType = UserType::firstOrCreate(['name' => 'client'], ['display_name' => 'Client', 'is_admin' => false]);
        $adminType = UserType::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'is_admin' => true]);
        $driverType = UserType::firstOrCreate(['name' => 'driver'], ['display_name' => 'Chauffeur', 'is_admin' => false]);
        $license = LicenseType::firstOrCreate(['code' => 'B'], ['name' => 'Permis B', 'is_active' => true]);

        $this->client = User::factory()->create([
            'user_type_id' => $clientType->id,
            'address' => '10 rue de Paris', 'postal_code' => '75001', 'city' => 'Paris', 'country' => 'France',
        ]);
        $this->admin = User::factory()->create(['user_type_id' => $adminType->id]);
        $this->driverUser = User::factory()->create(['user_type_id' => $driverType->id]);
        $this->driver = DriverProfile::create([
            'uuid' => (string) Str::uuid(), 'user_id' => $this->driverUser->id, 'license_type_id' => $license->id,
            'license_number' => 'LIC-OPS-1', 'employment_type' => 'independent', 'iban' => 'FR7630006000011234567890189',
        ]);
        $provider = VtcProviderProfile::create([
            'provider_type' => 'independent', 'driver_profile_id' => $this->driver->id, 'status' => 'active', 'activity_departments' => ['75'],
        ]);
        $provider->categories()->attach($this->van->id);
    }

    private function ride(array $overrides = []): VtcRide
    {
        return VtcRide::create(array_merge([
            'customer_id' => $this->client->id, 'ride_type' => 'scheduled', 'vtc_category_id' => $this->van->id,
            'pickup_address' => 'Paris', 'pickup_latitude' => 48.8566, 'pickup_longitude' => 2.3522,
            'dropoff_address' => 'Orly', 'dropoff_latitude' => 48.7262, 'dropoff_longitude' => 2.3652,
            'estimated_distance_km' => 18, 'estimated_duration_min' => 30, 'scheduled_at' => now()->subHour(),
            'passenger_count' => 2, 'fare' => 75, 'subtotal' => 75, 'taxes' => 15, 'final_price' => 90,
            'platform_fee' => 30, 'driver_earnings' => 60,
            'pricing' => ['minimum_fare' => 10, 'tax_rate' => 20, 'platform_fee_rate' => 33.33],
            'payment_channel' => 'card', 'status' => 'completed', 'driver_id' => $this->driver->id,
        ], $overrides));
    }

    private function balance(?string $service = null): float
    {
        return app(DriverLedgerService::class)->summaryFor($this->driver->fresh(), $service)['balance'];
    }

    public function test_mise_a_disposition_from_request_to_booking(): void
    {
        $mad = $this->postJson('/api/vtc/mad-requests', [
            'contact_name' => 'Jean Client', 'email' => $this->client->email, 'phone' => '+33 6 00 00 00 00',
            'vtc_category_id' => $this->van->uuid,
            'start_address' => '124 av de Paris, Villejuif', 'start_latitude' => 48.79, 'start_longitude' => 2.36,
            'start_at' => now()->addDays(20)->setTime(8, 0)->toIso8601String(),
            'passenger_count' => 4,
            'stops' => [
                ['address' => '40 rue Saint-Honoré, Paris', 'purpose' => 'Réunion', 'duration_minutes' => 180],
                ['address' => 'Aéroport CDG', 'purpose' => 'Retour', 'duration_minutes' => 0],
            ],
        ])->assertOk()->json('data');

        $this->actingAs($this->admin, 'api')->postJson("/api/admin/vtc/mad-requests/{$mad['id']}/quote", ['price' => 480])
            ->assertOk()->assertJsonPath('data.status', 'quoted');

        $this->actingAs($this->client, 'api')->postJson("/api/vtc/mad-requests/{$mad['id']}/accept", ['payment_channel' => 'cash', 'accept_terms' => true])
            ->assertOk()->assertJsonPath('data.status', 'awaiting_driver')->assertJsonPath('data.ride_type', 'mad');

        $this->assertEquals('accepted', VtcMadRequest::first()->status);
        $ride = VtcRide::where('ride_type', 'mad')->firstOrFail();
        $this->assertEquals(480.0, (float) $ride->final_price);

        // Drivers see it locked and ask for it by reference.
        $this->actingAs($this->driverUser, 'api')->postJson("/api/vtc/driver/marketplace/{$ride->uuid}/claim")->assertStatus(409);
        $this->actingAs($this->driverUser, 'api')->postJson("/api/vtc/driver/marketplace/{$ride->uuid}/request", ['message' => 'Disponible'])->assertOk();
        $this->assertDatabaseHas('vtc_mad_driver_requests', ['vtc_ride_id' => $ride->id]);
    }

    public function test_completed_cash_ride_leaves_the_driver_owing_the_commission(): void
    {
        app(VtcAccountingService::class)->recordCompletion($this->ride(['payment_channel' => 'cash']));

        $this->assertEquals(-30.0, $this->balance('vtc'));
        $this->assertEquals(0.0, $this->balance('lcp'));
        $this->assertEquals(2, DriverLedgerEntry::where('service_line', 'vtc')->count());

        // Idempotent.
        app(VtcAccountingService::class)->recordCompletion(VtcRide::first());
        $this->assertEquals(2, DriverLedgerEntry::where('service_line', 'vtc')->count());
    }

    public function test_late_cancellation_fee_is_charged_to_client_and_shared_with_driver(): void
    {
        $ride = $this->ride(['status' => 'assigned', 'ride_type' => 'immediate', 'accepted_at' => now()->subMinutes(10)]);

        $this->actingAs($this->client, 'api')->postJson("/api/vtc/rides/{$ride->uuid}/cancel")->assertOk();

        $charge = VtcClientCharge::firstOrFail();
        $this->assertEquals('cancellation_fee', $charge->reason);
        $this->assertEquals((float) config('lcp.vtc.cancellation.late_fee'), (float) $charge->amount);
        $this->assertGreaterThan(0, $this->balance('vtc'));
    }

    public function test_accepted_claim_compensates_driver_and_can_charge_client(): void
    {
        $ride = $this->ride(['payment_channel' => 'cash']);

        $claimId = $this->actingAs($this->driverUser, 'api')->postJson("/api/vtc/driver/rides/{$ride->uuid}/claims", [
            'type' => 'damage', 'description' => 'Siège arrière taché par le client.', 'amount_claimed' => 120,
        ])->assertOk()->json('data.id');

        $this->actingAs($this->admin, 'api')->postJson("/api/admin/vtc/claims/{$claimId}/decide", [
            'decision' => 'accept', 'amount' => 100, 'charge_client' => true,
        ])->assertOk();

        $this->assertEquals('accepted', VtcDriverClaim::first()->status);
        $this->assertEquals(100.0, $this->balance('vtc'));
        $this->assertEquals(100.0, (float) VtcClientCharge::where('reason', 'claim')->value('amount'));
    }

    public function test_payout_batch_pays_both_services_and_clears_the_balance(): void
    {
        $ledger = app(DriverLedgerService::class);
        $ledger->recordManual($this->driver, 'payout_due', 50, $this->admin, ['service_line' => 'lcp']);
        app(VtcAccountingService::class)->recordCompletion($this->ride());   // +60 VTC

        $batch = $this->actingAs($this->admin, 'api')->postJson('/api/admin/payout-batches')->assertOk()->json('data');
        $this->assertEquals(110.0, $batch['total']);
        $this->assertEquals(50.0, $batch['total_lcp']);
        $this->assertEquals(60.0, $batch['total_vtc']);

        // Paying before accounting validated is refused.
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/payout-batches/{$batch['id']}/pay")->assertStatus(422);

        $this->actingAs($this->admin, 'api')->postJson("/api/admin/payout-batches/{$batch['id']}/validate")->assertOk();
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/payout-batches/{$batch['id']}/pay")->assertOk()
            ->assertJsonPath('data.status', 'paid');

        $this->assertEquals(0.0, $this->balance());
        $this->assertEquals('paid', PayoutBatch::first()->status);
    }
}
