<?php

namespace Tests\Feature\Vtc;

use App\Mail\AdminEventMail;
use App\Models\DriverLedgerEntry;
use App\Models\DriverProfile;
use App\Models\LicenseType;
use App\Models\PaymentMethod;
use App\Models\Prix;
use App\Models\User;
use App\Models\UserType;
use App\Models\Vehicle;
use App\Models\VehicleBrand;
use App\Models\VehicleModel;
use App\Models\VtcCategory;
use App\Models\VtcClientCharge;
use App\Models\VtcPricingRule;
use App\Models\VtcProviderProfile;
use App\Models\VtcQuote;
use App\Models\VtcRide;
use App\Models\VtcVehicleProfile;
use App\Services\LocationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

/**
 * Ticket 07: an immediate ride is dispatched to the nearest eligible driver
 * and cancelled under policy (vtc_spec.md §5.7bis and §6.4). Everything goes
 * through HTTP (plus the scheduler command); the clock is frozen and moved by hand.
 */
class VtcImmediateDispatchHttpTest extends TestCase
{
    use RefreshDatabase;

    private const DRIVER = '/api/vtc/driver';

    // Pickup: Châtelet. One degree of latitude is about 111 km.
    private const LAT = 48.8584;

    private const LNG = 2.3470;

    private VtcCategory $berline;

    private VehicleModel $model;

    private User $client;

    private User $admin;

    private int $seq = 0;

    /** @var object{requests: array} */
    private object $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Queue::fake();
        Storage::fake('public');
        Carbon::setTestNow(Carbon::parse('2026-12-16 12:00:00'));

        config([
            'lcp.vtc.enabled' => true,
            'lcp.vtc.require_card_on_file' => false,
            'lcp.notifications.admin_email' => null,
            'lcp.vtc.dispatch.offer_seconds' => 30,
            'lcp.vtc.dispatch.max_attempts' => 5,
            'lcp.vtc.dispatch.radii_km' => [5, 10, 20],
            'lcp.vtc.dispatch.location_ttl_seconds' => 120,
            'lcp.vtc.cancellation.late_fee' => 5.00,
            'lcp.vtc.cancellation.free_minutes_after_accept' => 2,
            'lcp.vtc.cancellation.scheduled_free_hours_before' => 24,
            'lcp.vtc.cancellation.no_show_wait_minutes_immediate' => 10,
            'services.stripe.secret' => 'sk_test_fake',
            'services.stripe.test_secret' => 'sk_test_fake',
        ]);
        Prix::create(['montant' => 2.50, 'is_active' => true]);

        $this->berline = VtcCategory::create(['code' => 'berline', 'name' => 'Berline', 'max_passengers' => 4, 'max_luggage' => 3]);
        VtcPricingRule::create(['vtc_category_id' => $this->berline->id, 'multiplier' => 1.00]);
        $brand = VehicleBrand::create(['name' => 'Toyota', 'slug' => 'toyota', 'is_active' => true]);
        $this->model = VehicleModel::create(['vehicle_brand_id' => $brand->id, 'name' => 'Camry', 'slug' => 'camry', 'is_active' => true]);

        $clientType = UserType::firstOrCreate(['name' => 'client'], ['display_name' => 'Client', 'is_admin' => false]);
        $adminType = UserType::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'is_admin' => true]);
        $this->client = User::factory()->create([
            'user_type_id' => $clientType->id,
            'address' => '10 rue de Paris', 'postal_code' => '75001', 'city' => 'Paris', 'country' => 'France',
        ]);
        $this->admin = User::factory()->create(['user_type_id' => $adminType->id]);

        $this->mock(LocationService::class, function (MockInterface $mock) {
            $mock->shouldReceive('routeDistance')->andReturn(['distance_km' => 6.0, 'duration_minutes' => 20, 'source' => 'osrm']);
        });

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
        $state = $this->stripe = (object) ['requests' => []];

        ApiRequestor::setHttpClient(new class($state) implements ClientInterface
        {
            public function __construct(private object $state) {}

            public function request($method, $absUrl, $headers, $params, $hasFile)
            {
                $this->state->requests[] = [$method, $absUrl, $params];

                return [json_encode(['id' => 'pi_test_fee', 'object' => 'payment_intent', 'status' => 'succeeded']), 200, []];
            }
        });
    }

    /**
     * A validated driver, online (through HTTP), positioned $km north of the pickup.
     */
    private function driver(float $km, array $o = []): User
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
            'activity_departments' => ['75', '92', '93', '94'],
        ]);
        $provider->categories()->attach($this->berline->id);

        $vehicle = Vehicle::create([
            'vehicle_model_id' => $this->model->id, 'license_plate' => "AA-{$n}00-AA", 'year' => 2022, 'color' => 'Noir',
            'fuel_type' => 'hybrid', 'transmission' => 'automatic', 'passenger_capacity' => 4, 'luggage_capacity' => 3,
            'vehicle_class' => 'business', 'current_driver_id' => $profile->id,
        ]);
        $vtcVehicle = VtcVehicleProfile::create([
            'vehicle_id' => $vehicle->id, 'vtc_provider_profile_id' => $provider->id, 'body_type' => 'berline', 'status' => 'validated',
        ]);
        $vtcVehicle->categories()->attach($this->berline->id);
        $provider->update(['selected_vtc_vehicle_profile_id' => $vtcVehicle->id]);

        $this->as($user)->patchJson(self::DRIVER.'/session', ['online' => true])->assertOk();
        $this->km[$user->id] = $km;
        $this->ping($user);

        return $user;
    }

    /** @var array<int, float> */
    private array $km = [];

    /** The browser's periodic position report. */
    private function ping(User $driver): void
    {
        $this->as($driver)->patchJson(self::DRIVER.'/location', [
            'latitude' => self::LAT + $this->km[$driver->id] / 111.0,
            'longitude' => self::LNG,
        ])->assertOk();
    }

    private function pingAll(): void
    {
        foreach (array_keys($this->km) as $id) {
            $this->ping(User::find($id));
        }
    }

    private function as(User $user): static
    {
        return $this->actingAs($user, 'api');
    }

    /** Move the clock and let every online browser report its position again. */
    private function later(int $seconds): void
    {
        Carbon::setTestNow(now()->addSeconds($seconds));
        $this->pingAll();
    }

    /** Book an immediate cash ride through HTTP: dispatch starts at once. */
    private function bookImmediate(): VtcRide
    {
        $quote = $this->as($this->client)->postJson('/api/vtc/quotes', [
            'pickup_address' => 'Châtelet, Paris', 'pickup_latitude' => self::LAT, 'pickup_longitude' => self::LNG,
            'dropoff_address' => 'Gare du Nord', 'dropoff_latitude' => 48.8809, 'dropoff_longitude' => 2.3553,
            'scheduled_at' => now()->addMinutes(5)->toIso8601String(),
            'passenger_count' => 1,
            'email' => 'guest@example.com', 'phone' => '+33 6 00 00 00 00',
        ])->assertOk()->json('data');
        $this->as($this->client)->postJson("/api/vtc/quotes/{$quote['id']}/select", ['category_id' => $this->berline->uuid])->assertOk();

        $res = $this->as($this->client)->postJson('/api/vtc/rides', [
            'quote_id' => $quote['id'], 'payment_channel' => 'cash', 'accept_terms' => true,
        ]);
        $res->assertOk();


        return VtcRide::latest('id')->firstOrFail();
    }

    /** @return string[] uuids of the offers this driver currently sees. */
    private function offerIds(User $driver): array
    {
        return array_column($this->as($driver)->getJson(self::DRIVER.'/offers')->assertOk()->json('data'), 'id');
    }

    private function onlyOffer(User $driver): string
    {
        $ids = $this->offerIds($driver);
        $this->assertCount(1, $ids, 'expected exactly one live offer for this driver');

        return $ids[0];
    }

    private function decline(User $driver)
    {
        return $this->as($driver)->postJson(self::DRIVER.'/offers/'.$this->onlyOffer($driver).'/decline');
    }

    private function accept(User $driver)
    {
        return $this->as($driver)->postJson(self::DRIVER.'/offers/'.$this->onlyOffer($driver).'/accept');
    }

    private function adminAlerts(string $type)
    {
        return Mail::queued(AdminEventMail::class)->merge(Mail::sent(AdminEventMail::class))
            ->filter(fn (AdminEventMail $m) => $m->eventType === $type);
    }

    // ------------------------------------------------------------ dispatch

    public function test_booking_an_immediate_ride_offers_it_to_the_nearest_driver_only(): void
    {
        $far = $this->driver(4.0);
        $near = $this->driver(0.8);
        $middle = $this->driver(2.0);

        $ride = $this->bookImmediate();

        $this->assertSame('immediate', $ride->ride_type);
        $offers = $this->as($near)->getJson(self::DRIVER.'/offers')->assertOk()->json('data');
        $this->assertCount(1, $offers);
        $this->assertSame(30, $offers[0]['seconds_left']);
        $this->assertSame($ride->booking_reference, $offers[0]['ride']['booking_reference']);
        $this->assertSame([], $this->offerIds($middle));
        $this->assertSame([], $this->offerIds($far));
    }

    public function test_a_refusal_moves_the_offer_to_the_next_nearest_driver(): void
    {
        $far = $this->driver(4.0);
        $near = $this->driver(0.8);
        $middle = $this->driver(2.0);
        $this->bookImmediate();

        $this->decline($near)->assertOk();
        $this->assertSame([], $this->offerIds($near));
        $this->assertCount(1, $this->offerIds($middle));
        $this->assertSame([], $this->offerIds($far));

        $this->decline($middle)->assertOk();
        $this->assertCount(1, $this->offerIds($far));
    }

    public function test_accepting_an_offer_assigns_the_ride_and_sends_contacts_at_once(): void
    {
        $driver = $this->driver(1.0);
        $ride = $this->bookImmediate();

        $this->accept($driver)->assertOk()->assertJsonPath('data.status', 'assigned');

        $fresh = $ride->fresh();
        $this->assertSame($driver->driverProfile->id, $fresh->driver_id);
        $this->assertNotNull($fresh->details_sent_at);
        $this->assertSame([], $this->offerIds($driver));
    }

    public function test_an_offer_expires_after_thirty_seconds_and_goes_to_the_next_driver(): void
    {
        $first = $this->driver(1.0);
        $second = $this->driver(3.0);
        $this->bookImmediate();
        $offerId = $this->onlyOffer($first);

        // 29 s: still the first driver's.
        $this->later(29);
        $this->assertSame([$offerId], $this->offerIds($first));
        $this->assertSame([], $this->offerIds($second));

        // 31 s: expired; the next driver's own poll advances the ride.
        $this->later(2);
        $this->assertSame([], $this->offerIds($first));
        $this->assertCount(1, $this->offerIds($second));
        $this->as($first)->postJson(self::DRIVER."/offers/{$offerId}/accept")->assertStatus(409);
    }

    public function test_the_scheduler_command_moves_an_expired_offer_without_any_poll(): void
    {
        $first = $this->driver(1.0);
        $second = $this->driver(3.0);
        $secondProviderId = VtcProviderProfile::where('driver_profile_id', $second->driverProfile->id)->value('id');
        $this->bookImmediate();
        $firstOffer = $this->onlyOffer($first);

        $this->later(31);
        $this->artisan('vtc:dispatch-tick')->assertSuccessful();

        // Read straight after the command: the offers poll would also advance it.
        $this->assertSame('expired', \App\Models\VtcDispatchOffer::where('uuid', $firstOffer)->value('response'));
        $this->assertNotNull(\App\Models\VtcDispatchOffer::pending()->where('vtc_provider_profile_id', $secondProviderId)->first());
    }

    public function test_search_widens_from_5_to_10_to_20_km_and_never_beyond(): void
    {
        $a = $this->driver(3.0);   // inside 5 km
        $b = $this->driver(8.0);   // inside 10 km
        $c = $this->driver(15.0);  // inside 20 km
        $d = $this->driver(27.0);  // beyond every ring
        $ride = $this->bookImmediate();

        $this->assertCount(1, $this->offerIds($a));
        $this->decline($a)->assertOk();
        $this->assertCount(1, $this->offerIds($b));
        $this->decline($b)->assertOk();
        $this->assertCount(1, $this->offerIds($c));
        $this->decline($c)->assertOk();

        $this->assertSame([], $this->offerIds($d));
        $this->assertSame('published', $ride->fresh()->dispatch_status);
    }

    public function test_a_driver_beyond_the_first_ring_still_gets_the_offer_when_nobody_is_closer(): void
    {
        $only = $this->driver(14.0);
        $this->bookImmediate();

        $this->assertCount(1, $this->offerIds($only));
    }

    public function test_at_most_five_offers_are_sent_then_the_ride_is_published_and_admin_alerted(): void
    {
        $drivers = [];
        foreach ([0.5, 1.0, 1.5, 2.0, 2.5, 3.0] as $km) {
            $drivers[] = $this->driver($km);
        }
        $ride = $this->bookImmediate();

        foreach (array_slice($drivers, 0, 5) as $driver) {
            $this->decline($driver)->assertOk();
        }

        $fresh = $ride->fresh();
        $this->assertSame(5, $fresh->dispatch_attempts);
        $this->assertSame('published', $fresh->dispatch_status);
        $this->assertNotNull($fresh->published_to_marketplace_at);
        $this->assertSame([], $this->offerIds($drivers[5]), 'a sixth offer must never be sent');
        $this->assertCount(1, $this->adminAlerts('vtc_dispatch_failed'));

        // The client is told the search goes on.
        $this->as($this->client)->getJson('/api/notifications')->assertOk();
    }

    public function test_unanswered_offers_exhaust_the_attempts_and_publish_the_ride(): void
    {
        foreach ([0.5, 1.0, 1.5, 2.0, 2.5] as $km) {
            $this->driver($km);
        }
        $ride = $this->bookImmediate();

        for ($i = 0; $i < 5; $i++) {
            $this->later(31);
            $this->artisan('vtc:dispatch-tick')->assertSuccessful();
        }

        $this->assertSame('published', $ride->fresh()->dispatch_status);
        $this->assertCount(1, $this->adminAlerts('vtc_dispatch_failed'));
    }

    public function test_a_published_ride_appears_on_the_marketplace_and_can_be_claimed(): void
    {
        $driver = $this->driver(1.0);
        $ride = $this->bookImmediate();
        $this->decline($driver)->assertOk();

        $this->assertSame('published', $ride->fresh()->dispatch_status);
        $listed = $this->as($driver)->getJson(self::DRIVER.'/marketplace')->assertOk()->json('data');
        $this->assertSame([$ride->uuid], array_column($listed, 'id'));

        $this->as($driver)->postJson(self::DRIVER."/marketplace/{$ride->uuid}/claim")->assertOk();
        $this->assertSame($driver->driverProfile->id, $ride->fresh()->driver_id);
    }

    public function test_nobody_online_publishes_the_ride_at_once_and_alerts_admin(): void
    {
        $ride = $this->bookImmediate();

        $this->assertSame('published', $ride->fresh()->dispatch_status);
        $this->assertCount(1, $this->adminAlerts('vtc_dispatch_failed'));
    }

    public function test_drivers_offline_or_silent_for_two_minutes_receive_no_offer(): void
    {
        $offline = $this->driver(0.5);
        $this->as($offline)->patchJson(self::DRIVER.'/session', ['online' => false])->assertOk();
        $silent = $this->driver(1.0);
        $available = $this->driver(3.0);

        // The silent driver's tab closed 3 minutes ago; the others keep pinging.
        Carbon::setTestNow(now()->addMinutes(3));
        $this->ping($available);
        $this->ping($offline);

        $this->bookImmediate();

        $this->assertSame([], $this->offerIds($offline));
        $this->assertSame([], $this->offerIds($silent));
        $this->assertCount(1, $this->offerIds($available));
    }

    public function test_a_driver_who_stopped_pinging_is_set_offline_by_the_sweep(): void
    {
        $silent = $this->driver(1.0);
        $active = $this->driver(2.0);

        Carbon::setTestNow(now()->addSeconds(121));
        $this->ping($active);
        $this->artisan('vtc:dispatch-tick')->assertSuccessful();

        $this->as($silent)->getJson(self::DRIVER.'/session')->assertOk()->assertJsonPath('data.is_online', false);
        $this->as($active)->getJson(self::DRIVER.'/session')->assertOk()->assertJsonPath('data.is_online', true);
    }

    public function test_a_driver_already_holding_an_offer_is_not_offered_a_second_ride(): void
    {
        $solo = $this->driver(1.0);
        $second = $this->driver(2.0);
        $this->bookImmediate();
        $this->bookImmediate();

        $this->assertCount(1, $this->offerIds($solo));
        $this->assertCount(1, $this->offerIds($second));
    }

    public function test_only_one_of_two_accepts_wins_after_the_ride_is_cancelled(): void
    {
        $driver = $this->driver(1.0);
        $ride = $this->bookImmediate();
        $offerId = $this->onlyOffer($driver);

        $this->as($this->client)->postJson("/api/vtc/rides/{$ride->uuid}/cancel")->assertOk();

        $this->as($driver)->postJson(self::DRIVER."/offers/{$offerId}/accept")->assertStatus(409);
        $this->assertSame([], $this->offerIds($driver));
    }

    // ------------------------------------------------------------ client cancellation

    public function test_cancelling_before_any_acceptance_is_free_and_stops_the_dispatch(): void
    {
        $first = $this->driver(1.0);
        $second = $this->driver(2.0);
        $ride = $this->bookImmediate();

        $this->as($this->client)->getJson("/api/vtc/rides/{$ride->uuid}/cancellation-quote")
            ->assertOk()->assertJsonPath('data.fee', 0)->assertJsonPath('data.self_service', true);
        $this->as($this->client)->postJson("/api/vtc/rides/{$ride->uuid}/cancel")
            ->assertOk()->assertJsonPath('data.status', 'cancelled_by_client');

        $fresh = $ride->fresh();
        $this->assertSame(0.0, (float) $fresh->cancellation_fee);
        $this->assertSame(0, VtcClientCharge::count());
        $this->assertSame([], $this->offerIds($first));
        $this->assertSame([], $this->offerIds($second));
    }

    public function test_cancelling_a_published_ride_is_free_and_removes_it_from_the_marketplace(): void
    {
        $driver = $this->driver(1.0);
        $ride = $this->bookImmediate();
        $this->decline($driver)->assertOk();

        $this->as($this->client)->postJson("/api/vtc/rides/{$ride->uuid}/cancel")->assertOk();

        $this->assertSame([], $this->as($driver)->getJson(self::DRIVER.'/marketplace')->json('data'));
        $this->assertSame(0, VtcClientCharge::count());
    }

    public function test_cancelling_within_two_minutes_of_acceptance_is_free(): void
    {
        $driver = $this->driver(1.0);
        $ride = $this->bookImmediate();
        $this->accept($driver)->assertOk();

        $this->later(119);
        $this->as($this->client)->getJson("/api/vtc/rides/{$ride->uuid}/cancellation-quote")->assertJsonPath('data.fee', 0);
        $this->as($this->client)->postJson("/api/vtc/rides/{$ride->uuid}/cancel")->assertOk();

        $this->assertSame(0.0, (float) $ride->fresh()->cancellation_fee);
        $this->assertSame(0, VtcClientCharge::count());
        $this->assertSame(0, DriverLedgerEntry::where('service_line', 'vtc')->count());
    }

    public function test_cancelling_after_the_grace_period_charges_the_fee_and_pays_the_driver(): void
    {
        $driver = $this->driver(1.0);
        $ride = $this->bookImmediate();
        $this->accept($driver)->assertOk();
        $this->as($driver)->postJson(self::DRIVER."/rides/{$ride->uuid}/en-route")->assertOk();

        $this->later(180);
        $this->as($this->client)->getJson("/api/vtc/rides/{$ride->uuid}/cancellation-quote")->assertJsonPath('data.fee', 5);
        $this->as($this->client)->postJson("/api/vtc/rides/{$ride->uuid}/cancel")
            ->assertOk()->assertJsonPath('data.status', 'cancelled_by_client');

        $this->assertSame(5.0, (float) $ride->fresh()->cancellation_fee);
        $charge = VtcClientCharge::firstOrFail();
        $this->assertSame($this->client->id, $charge->user_id);
        $this->assertSame('cancellation_fee', $charge->reason);
        $this->assertSame('pending', $charge->status);
        $this->assertSame(5.0, (float) $charge->amount);

        // The driver who was on his way gets the fee minus LCP's commission.
        $entry = DriverLedgerEntry::where('vtc_ride_id', $ride->id)->firstOrFail();
        $this->assertSame($driver->driverProfile->id, $entry->driver_profile_id);
        $this->assertGreaterThan(0, (float) $entry->amount);
        $this->assertLessThan(5.0, (float) $entry->amount);

        $this->assertCount(1, $this->adminAlerts('vtc_late_cancellation'));
    }

    public function test_the_late_fee_is_taken_from_the_saved_card_when_an_admin_charges_it(): void
    {
        $driver = $this->driver(1.0);
        $ride = $this->bookImmediate();
        PaymentMethod::create([
            'user_id' => $this->client->id, 'type' => 'card', 'gateway' => 'stripe',
            'gateway_payment_method_id' => 'pm_test_saved', 'card_brand' => 'visa', 'card_last_four' => '4242',
            'card_exp_month' => 12, 'card_exp_year' => 2030, 'is_default' => true,
        ]);
        $this->accept($driver)->assertOk();
        $this->later(180);
        $this->as($this->client)->postJson("/api/vtc/rides/{$ride->uuid}/cancel")->assertOk();
        $charge = VtcClientCharge::firstOrFail();

        $this->as($this->admin)->postJson("/api/admin/vtc/client-charges/{$charge->uuid}/charge")->assertOk();

        $this->assertSame('charged', $charge->fresh()->status);
        $this->assertNotEmpty($this->stripe->requests);
    }

    public function test_a_ride_in_progress_cannot_be_self_cancelled(): void
    {
        $driver = $this->driver(1.0);
        $ride = $this->bookImmediate();
        $this->accept($driver)->assertOk();
        $ride->update(['status' => 'in_progress', 'started_at' => now()]);

        $this->as($this->client)->postJson("/api/vtc/rides/{$ride->uuid}/cancel")->assertStatus(422);
    }

    public function test_another_client_cannot_cancel_the_ride(): void
    {
        $this->driver(1.0);
        $ride = $this->bookImmediate();
        $stranger = User::factory()->create(['user_type_id' => $this->client->user_type_id]);

        $this->as($stranger)->postJson("/api/vtc/rides/{$ride->uuid}/cancel")->assertStatus(404);
        $this->assertSame('awaiting_driver', $ride->fresh()->status);
    }

    public function test_scheduled_rides_are_not_self_service_and_carry_the_late_fee_inside_24_hours(): void
    {
        $soon = $this->scheduledRide(now()->addHours(10));
        $later = $this->scheduledRide(now()->addDays(3));

        $this->as($this->client)->postJson("/api/vtc/rides/{$soon->uuid}/cancel")->assertStatus(422);
        $this->as($this->client)->postJson("/api/vtc/rides/{$soon->uuid}/request-cancellation", ['reason' => 'Changement de plan'])->assertOk();
        $this->as($this->client)->postJson("/api/vtc/rides/{$later->uuid}/request-cancellation", ['reason' => 'Changement de plan'])->assertOk();

        $this->as($this->admin)->postJson("/api/admin/vtc/rides/{$soon->uuid}/cancel", ['reason' => 'Demande client'])->assertOk();
        $this->as($this->admin)->postJson("/api/admin/vtc/rides/{$later->uuid}/cancel", ['reason' => 'Demande client'])->assertOk();

        $this->assertSame(5.0, (float) $soon->fresh()->cancellation_fee);
        $this->assertSame(0.0, (float) $later->fresh()->cancellation_fee);
        $this->assertSame(1, VtcClientCharge::where('vtc_ride_id', $soon->id)->count());
        $this->assertSame(0, VtcClientCharge::where('vtc_ride_id', $later->id)->count());
    }

    private function scheduledRide(Carbon $at): VtcRide
    {
        return VtcRide::create([
            'customer_id' => $this->client->id, 'ride_type' => 'scheduled', 'vtc_category_id' => $this->berline->id,
            'pickup_address' => 'Gare de Lyon, Paris', 'pickup_latitude' => 48.8443, 'pickup_longitude' => 2.3744,
            'dropoff_address' => 'La Défense', 'dropoff_latitude' => 48.8918, 'dropoff_longitude' => 2.2384,
            'estimated_distance_km' => 15, 'estimated_duration_min' => 40, 'scheduled_at' => $at, 'passenger_count' => 1,
            'fare' => 50, 'subtotal' => 50, 'taxes' => 10, 'final_price' => 60, 'platform_fee' => 20, 'driver_earnings' => 40,
            'pricing' => [], 'payment_channel' => 'cash', 'status' => 'awaiting_driver',
        ]);
    }

    // ------------------------------------------------------------ no-show

    private function arrivedRide(User $driver): VtcRide
    {
        $ride = $this->bookImmediate();
        $this->accept($driver)->assertOk();
        $this->as($driver)->postJson(self::DRIVER."/rides/{$ride->uuid}/arrived")->assertOk();

        return $ride;
    }

    public function test_no_show_needs_the_full_wait_and_proof_then_charges_the_minimum_fare(): void
    {
        $driver = $this->driver(1.0);
        $ride = $this->arrivedRide($driver);
        $proof = ['latitude' => self::LAT, 'longitude' => self::LNG];

        // Too early.
        $this->later(9 * 60);
        $this->as($driver)->postJson(self::DRIVER."/rides/{$ride->uuid}/no-show", $proof)->assertStatus(422);

        // Wait is over, but no proof at all.
        $this->later(2 * 60);
        $this->as($driver)->postJson(self::DRIVER."/rides/{$ride->uuid}/no-show")->assertStatus(422);
        $this->assertSame('arrived', $ride->fresh()->status);

        // With a position proof.
        $this->as($driver)->postJson(self::DRIVER."/rides/{$ride->uuid}/no-show", $proof)
            ->assertOk()->assertJsonPath('data.status', 'no_show');

        $fresh = $ride->fresh();
        $minimumTtc = round((float) $fresh->pricing['minimum_fare'] * (1 + (float) $fresh->pricing['tax_rate'] / 100), 2);
        $this->assertSame($minimumTtc, (float) $fresh->cancellation_fee);
        $charge = VtcClientCharge::firstOrFail();
        $this->assertSame('no_show_fee', $charge->reason);
        $this->assertSame($minimumTtc, (float) $charge->amount);
        $this->assertSame($this->client->id, $charge->user_id);

        $entry = DriverLedgerEntry::where('vtc_ride_id', $ride->id)->firstOrFail();
        $this->assertSame($driver->driverProfile->id, $entry->driver_profile_id);
        $this->assertGreaterThan(0, (float) $entry->amount);
        $this->assertCount(1, $this->adminAlerts('vtc_no_show'));
    }

    public function test_no_show_can_be_proved_with_a_photo(): void
    {
        $driver = $this->driver(1.0);
        $ride = $this->arrivedRide($driver);
        $this->later(11 * 60);

        $this->as($driver)->post(self::DRIVER."/rides/{$ride->uuid}/no-show", ['photo' => UploadedFile::fake()->image('proof.jpg')], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.status', 'no_show');
    }

    public function test_no_show_is_refused_before_the_driver_declares_his_arrival(): void
    {
        $driver = $this->driver(1.0);
        $ride = $this->bookImmediate();
        $this->accept($driver)->assertOk();

        $this->later(20 * 60);
        $this->as($driver)->postJson(self::DRIVER."/rides/{$ride->uuid}/no-show", ['latitude' => self::LAT, 'longitude' => self::LNG])->assertStatus(422);
    }

    public function test_only_the_assigned_driver_can_declare_a_no_show(): void
    {
        $driver = $this->driver(1.0);
        $other = $this->driver(2.0);
        $ride = $this->arrivedRide($driver);
        $this->later(11 * 60);

        $this->as($other)->postJson(self::DRIVER."/rides/{$ride->uuid}/no-show", ['latitude' => self::LAT, 'longitude' => self::LNG])->assertStatus(404);
    }

    // ------------------------------------------------------------ withdrawal

    public function test_driver_withdrawal_redispatches_an_immediate_ride_to_the_next_driver(): void
    {
        $first = $this->driver(1.0);
        $second = $this->driver(3.0);
        $ride = $this->bookImmediate();
        $this->accept($first)->assertOk();

        $this->as($first)->postJson(self::DRIVER."/rides/{$ride->uuid}/withdraw", ['reason' => 'Panne de voiture'])->assertOk();

        $fresh = $ride->fresh();
        $this->assertSame('awaiting_driver', $fresh->status);
        $this->assertNull($fresh->driver_id);
        $this->assertNull($fresh->accepted_at);
        $this->assertSame([], $this->offerIds($first), 'the withdrawing driver is not asked again');
        $this->assertCount(1, $this->offerIds($second));
        $this->assertCount(1, $this->adminAlerts('vtc_driver_withdrawn'));

        $this->accept($second)->assertOk()->assertJsonPath('data.status', 'assigned');
    }

    public function test_when_nobody_else_is_left_a_withdrawn_immediate_ride_is_published_and_admin_alerted(): void
    {
        $only = $this->driver(1.0);
        $ride = $this->bookImmediate();
        $this->accept($only)->assertOk();

        $this->as($only)->postJson(self::DRIVER."/rides/{$ride->uuid}/withdraw", ['reason' => 'Panne de voiture'])->assertOk();

        $this->assertSame('published', $ride->fresh()->dispatch_status);
        $this->assertCount(1, $this->adminAlerts('vtc_dispatch_failed'));
    }

    public function test_a_withdrawn_ride_carries_on_with_the_remaining_offers(): void
    {
        $drivers = [];
        foreach ([0.5, 1.0, 1.5, 2.0, 2.5, 3.0] as $km) {
            $drivers[] = $this->driver($km);
        }
        $ride = $this->bookImmediate();
        $this->decline($drivers[0])->assertOk();
        $this->decline($drivers[1])->assertOk();
        $this->accept($drivers[2])->assertOk();

        $this->as($drivers[2])->postJson(self::DRIVER."/rides/{$ride->uuid}/withdraw", ['reason' => 'Panne de voiture'])->assertOk();

        $this->assertCount(1, $this->offerIds($drivers[3]));
    }

    public function test_the_client_can_still_cancel_after_a_withdrawal_for_free(): void
    {
        $first = $this->driver(1.0);
        $ride = $this->bookImmediate();
        $this->accept($first)->assertOk();
        $this->later(600);
        $this->as($first)->postJson(self::DRIVER."/rides/{$ride->uuid}/withdraw", ['reason' => 'Panne de voiture'])->assertOk();

        $this->as($this->client)->getJson("/api/vtc/rides/{$ride->uuid}/cancellation-quote")->assertJsonPath('data.fee', 0);
        $this->as($this->client)->postJson("/api/vtc/rides/{$ride->uuid}/cancel")->assertOk();
        $this->assertSame(0, VtcClientCharge::count());
    }

    // ------------------------------------------------------------ review fixes

    public function test_a_refused_admin_assignment_leaves_the_dispatch_untouched(): void
    {
        $offered = $this->driver(1.0);
        $blocked = $this->driver(2.0);
        VtcProviderProfile::where('driver_profile_id', $blocked->driverProfile->id)->update(['status' => 'blocked']);
        $ride = $this->bookImmediate();
        $this->assertCount(1, $this->offerIds($offered));

        $provider = VtcProviderProfile::where('driver_profile_id', $blocked->driverProfile->id)->firstOrFail();
        $this->as($this->admin)->postJson("/api/admin/vtc/rides/{$ride->uuid}/assign", ['provider_id' => $provider->uuid])
            ->assertStatus(422);

        // The search for a driver carries on: the first driver still holds his offer.
        $this->assertCount(1, $this->offerIds($offered));
        $this->assertNotNull($ride->fresh()->dispatch_status);
    }

    public function test_an_unpaid_ride_cannot_be_given_a_driver_by_an_admin(): void
    {
        $driver = $this->driver(1.0);
        $ride = $this->bookImmediate();
        $ride->update(['status' => 'pending_payment', 'dispatch_status' => null]);
        $provider = VtcProviderProfile::where('driver_profile_id', $driver->driverProfile->id)->firstOrFail();

        $this->as($this->admin)->postJson("/api/admin/vtc/rides/{$ride->uuid}/assign", ['provider_id' => $provider->uuid])
            ->assertStatus(422);

        $this->assertSame('pending_payment', $ride->fresh()->status);
        $this->assertNull($ride->fresh()->driver_id);
    }

    public function test_accepting_an_offer_for_a_ride_no_longer_open_retires_the_offer(): void
    {
        $driver = $this->driver(1.0);
        $ride = $this->bookImmediate();
        $offerId = $this->onlyOffer($driver);
        $ride->update(['status' => 'on_hold']);

        $this->as($driver)->postJson(self::DRIVER."/offers/{$offerId}/accept")->assertStatus(409);

        $this->assertSame([], $this->offerIds($driver));
    }
}
