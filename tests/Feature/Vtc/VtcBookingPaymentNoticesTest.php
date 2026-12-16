<?php

namespace Tests\Feature\Vtc;

use App\Mail\AdminEventMail;
use App\Mail\VtcRideMail;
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
use App\Models\VtcPricingRule;
use App\Models\VtcProviderProfile;
use App\Models\VtcQuote;
use App\Models\VtcRide;
use App\Models\VtcVehicleProfile;
use App\Services\LocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

/**
 * Ticket 03 — booking from a simulation, card / cash payment, and the
 * scheduled notices (vtc_spec.md §4.5, §7.4, §6.2). Everything goes through
 * HTTP and the vtc:process-rides command; Stripe is a fake HTTP client and
 * the clock is moved with travelTo().
 */
class VtcBookingPaymentNoticesTest extends TestCase
{
    use RefreshDatabase;

    private User $client;

    private User $admin;

    private VtcCategory $eco;

    private VtcPricingRule $rule;

    /** @var array{payment_status: string, requests: array} */
    private object $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        config([
            'lcp.vtc.enabled' => true,
            'lcp.vtc.require_card_on_file' => false,
            'lcp.notifications.admin_email' => null,
            'services.stripe.secret' => 'sk_test_fake',
            'services.stripe.test_secret' => 'sk_test_fake',
        ]);
        Prix::create(['montant' => 2.50, 'is_active' => true]);

        $this->eco = VtcCategory::create(['code' => 'eco', 'name' => 'Eco', 'max_passengers' => 4, 'max_luggage' => 3]);
        $this->rule = VtcPricingRule::create(['vtc_category_id' => $this->eco->id, 'multiplier' => 1.00]);

        $clientType = UserType::firstOrCreate(['name' => 'client'], ['display_name' => 'Client', 'is_admin' => false]);
        $adminType = UserType::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'is_admin' => true]);

        $this->client = User::factory()->create([
            'user_type_id' => $clientType->id,
            'address' => '10 rue de Paris', 'postal_code' => '75001', 'city' => 'Paris', 'country' => 'France',
        ]);
        $this->admin = User::factory()->create(['user_type_id' => $adminType->id]);

        $this->mock(LocationService::class, function (MockInterface $mock) {
            $mock->shouldReceive('routeDistance')->andReturn(['distance_km' => 20.0, 'duration_minutes' => 30, 'source' => 'osrm']);
        });

        $this->fakeStripe();
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        parent::tearDown();
    }

    private function fakeStripe(): void
    {
        $state = $this->stripe = (object) ['payment_status' => 'unpaid', 'requests' => []];

        ApiRequestor::setHttpClient(new class($state) implements ClientInterface
        {
            public function __construct(private object $state) {}

            public function request($method, $absUrl, $headers, $params, $hasFile)
            {
                $this->state->requests[] = [$method, $absUrl, $params];
                $body = [
                    'id' => 'cs_test_fake_1',
                    'object' => 'checkout.session',
                    'url' => 'https://checkout.stripe.test/pay/cs_test_fake_1',
                    'payment_status' => $method === 'get' ? $this->state->payment_status : 'unpaid',
                ];

                return [json_encode($body), 200, []];
            }
        });
    }

    private function quote(array $overrides = []): VtcQuote
    {
        $quote = $this->postJson('/api/vtc/quotes', array_merge([
            'pickup_address' => 'A', 'pickup_latitude' => 48.89, 'pickup_longitude' => 2.33,
            'dropoff_address' => 'B', 'dropoff_latitude' => 48.83, 'dropoff_longitude' => 2.35,
            'scheduled_at' => now()->addDays(2)->toIso8601String(),
            'passenger_count' => 1,
            'email' => 'guest@example.com',
            'phone' => '+33 6 00 00 00 00',
        ], $overrides))->assertOk()->json('data');

        $this->postJson("/api/vtc/quotes/{$quote['id']}/select", ['category_id' => $this->eco->uuid])->assertOk();

        return VtcQuote::where('uuid', $quote['id'])->firstOrFail();
    }

    private function book(VtcQuote $quote, string $channel, array $extra = [])
    {
        return $this->actingAs($this->client, 'api')->postJson('/api/vtc/rides', array_merge([
            'quote_id' => $quote->uuid,
            'payment_channel' => $channel,
            'accept_terms' => true,
        ], $extra));
    }

    private function cashRide(array $quoteOverrides = []): VtcRide
    {
        $this->book($this->quote($quoteOverrides), 'cash')->assertOk();

        return VtcRide::latest('id')->firstOrFail();
    }

    /** Ride mails of one kind sent to one address (queued or sent). */
    private function rideMails(string $kind, string $email)
    {
        return Mail::queued(VtcRideMail::class)->merge(Mail::sent(VtcRideMail::class))
            ->filter(fn (VtcRideMail $m) => $m->kind === $kind && $m->hasTo($email));
    }

    private function adminAlerts(string $eventType)
    {
        return Mail::queued(AdminEventMail::class)->merge(Mail::sent(AdminEventMail::class))
            ->filter(fn (AdminEventMail $m) => $m->eventType === $eventType);
    }

    private function driver(): User
    {
        $driverType = UserType::firstOrCreate(['name' => 'driver'], ['display_name' => 'Chauffeur', 'is_admin' => false]);
        $license = LicenseType::firstOrCreate(['code' => 'B'], ['name' => 'Permis B', 'is_active' => true]);
        $brand = VehicleBrand::create(['name' => 'Mercedes-Benz', 'slug' => 'mercedes-benz', 'is_active' => true]);
        $model = VehicleModel::create(['vehicle_brand_id' => $brand->id, 'name' => 'Classe E', 'slug' => 'classe-e', 'is_active' => true]);

        $user = User::factory()->create(['user_type_id' => $driverType->id, 'first_name' => 'Karim', 'last_name' => 'Chauffeur', 'phone' => '+33 6 12 34 56 78']);
        $profile = DriverProfile::create([
            'uuid' => (string) Str::uuid(), 'user_id' => $user->id, 'license_type_id' => $license->id,
            'license_number' => 'LIC-T03', 'employment_type' => 'independent',
        ]);
        $provider = VtcProviderProfile::create([
            'provider_type' => 'independent', 'driver_profile_id' => $profile->id, 'status' => 'active',
            'activity_departments' => ['75', '92', '93', '94'],
        ]);
        $provider->categories()->attach($this->eco->id);

        $vehicle = Vehicle::create([
            'vehicle_model_id' => $model->id, 'license_plate' => 'AB-123-CD', 'year' => 2022, 'color' => 'Noir',
            'fuel_type' => 'hybrid', 'transmission' => 'automatic', 'passenger_capacity' => 4, 'luggage_capacity' => 3,
            'vehicle_class' => 'business', 'current_driver_id' => $profile->id,
        ]);
        $vtcVehicle = VtcVehicleProfile::create([
            'vehicle_id' => $vehicle->id, 'vtc_provider_profile_id' => $provider->id, 'body_type' => 'berline', 'status' => 'validated',
        ]);
        $vtcVehicle->categories()->attach($this->eco->id);
        $provider->update(['selected_vtc_vehicle_profile_id' => $vtcVehicle->id]);

        return $user;
    }

    private function claim(User $driver, VtcRide $ride): void
    {
        $this->actingAs($driver, 'api')->postJson("/api/vtc/driver/marketplace/{$ride->uuid}/claim")->assertOk();
    }

    // ------------------------------------------------------------------ 409

    public function test_booking_answers_409_when_the_price_changed_since_the_simulation(): void
    {
        $quote = $this->quote();
        $this->assertEquals(60.0, (float) $quote->selected_price);

        // An admin raises the category price after the client saw 60 €.
        $this->rule->update(['multiplier' => 1.50]);

        $this->book($quote, 'cash')
            ->assertStatus(409)
            ->assertJsonPath('data.code', 'price_updated')
            ->assertJsonPath('data.new_price', 90);

        $this->assertDatabaseCount('vtc_rides', 0);

        // Confirming the new amount books at that price.
        $this->book($quote, 'cash')->assertOk()->assertJsonPath('data.price.final_price', 90);
    }

    // ------------------------------------------------------- card on file

    public function test_cash_booking_requires_a_card_on_file_when_enforced(): void
    {
        config(['lcp.vtc.require_card_on_file' => true]);
        $quote = $this->quote();

        $this->book($quote, 'cash')->assertStatus(422)->assertJsonPath('data.code', 'card_required');
        $this->assertDatabaseCount('vtc_rides', 0);

        PaymentMethod::create([
            'user_id' => $this->client->id, 'gateway' => 'stripe', 'gateway_payment_method_id' => 'pm_fake',
            'type' => 'card', 'card_brand' => 'visa', 'card_last_four' => '4242', 'card_exp_month' => 12, 'card_exp_year' => 2030,
            'is_default' => true,
        ]);

        $this->book($quote, 'cash')->assertOk()->assertJsonPath('data.status', 'awaiting_driver');
    }

    // ------------------------------------------------------------ reference

    public function test_booking_reference_has_the_vtc_format_and_is_unique(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 16)->setTime(10, 0));

        $references = [];
        foreach (range(1, 4) as $i) {
            $references[] = $this->book($this->quote(), 'cash')->assertOk()->json('data.booking_reference');
        }

        foreach ($references as $reference) {
            $this->assertMatchesRegularExpression('/^VTC-\d{8}-[A-Z0-9]{5}$/', $reference);
            $this->assertStringStartsWith('VTC-20261216-', $reference);
        }
        $this->assertCount(4, array_unique($references));
    }

    // --------------------------------------------------------- Stripe card

    public function test_card_booking_is_paid_through_checkout_and_becomes_firm(): void
    {
        $this->book($this->quote(), 'card')->assertOk()->assertJsonPath('data.status', 'pending_payment');
        $ride = VtcRide::firstOrFail();
        $this->assertNull($ride->confirmed_at);
        $this->assertCount(0, $this->rideMails('booking_confirmed', $this->client->email));

        $this->actingAs($this->client, 'api')->postJson("/api/vtc/rides/{$ride->uuid}/checkout", [
            'success_url' => 'https://app.test/vtc/merci', 'cancel_url' => 'https://app.test/vtc/annule',
        ])->assertOk()
            ->assertJsonPath('data.session_id', 'cs_test_fake_1')
            ->assertJsonPath('data.checkout_url', 'https://checkout.stripe.test/pay/cs_test_fake_1');

        // Stripe was asked for exactly the ride's price, in cents.
        [$method, $url, $params] = $this->stripe->requests[0];
        $this->assertSame('post', $method);
        $this->assertStringEndsWith('/v1/checkout/sessions', $url);
        $this->assertSame(6000, $params['line_items'][0]['price_data']['unit_amount']);

        // The client comes back before paying: still not firm.
        $this->stripe->payment_status = 'unpaid';
        $this->actingAs($this->client, 'api')->getJson('/api/vtc/payments/verify?session_id=cs_test_fake_1')->assertStatus(422);
        $this->assertEquals('pending_payment', $ride->fresh()->status);

        // Paid.
        $this->stripe->payment_status = 'paid';
        $this->actingAs($this->client, 'api')->getJson('/api/vtc/payments/verify?session_id=cs_test_fake_1')
            ->assertOk()
            ->assertJsonPath('data.status', 'awaiting_driver')
            ->assertJsonPath('data.payment_status', 'paid');

        $this->assertNotNull($ride->fresh()->confirmed_at);
        $this->assertCount(1, $this->rideMails('booking_confirmed', $this->client->email));

        // Verifying again changes nothing and sends nothing more.
        $this->actingAs($this->client, 'api')->getJson('/api/vtc/payments/verify?session_id=cs_test_fake_1')->assertOk();
        $this->assertEquals(60.0, (float) $ride->fresh()->amount_paid);
        $this->assertCount(1, $this->rideMails('booking_confirmed', $this->client->email));
    }

    public function test_another_client_cannot_verify_my_payment(): void
    {
        $this->book($this->quote(), 'card')->assertOk();
        $ride = VtcRide::firstOrFail();
        $this->actingAs($this->client, 'api')->postJson("/api/vtc/rides/{$ride->uuid}/checkout", [
            'success_url' => 'https://app.test/ok', 'cancel_url' => 'https://app.test/ko',
        ])->assertOk();

        $stranger = User::factory()->create(['user_type_id' => $this->client->user_type_id]);
        $this->stripe->payment_status = 'paid';
        $this->actingAs($stranger, 'api')->getJson('/api/vtc/payments/verify?session_id=cs_test_fake_1')->assertNotFound();
        $this->assertEquals('pending_payment', $ride->fresh()->status);
    }

    // -------------------------------------------------- confirmation notice

    public function test_booking_confirmation_promises_the_driver_details_24h_before(): void
    {
        $this->book($this->quote(), 'cash')->assertOk();

        $this->assertCount(1, $this->rideMails('booking_confirmed', $this->client->email));

        $notice = collect($this->actingAs($this->client, 'api')->getJson('/api/notifications')->assertOk()->json('data'))
            ->firstWhere('type', 'vtc_booking_confirmed');

        $this->assertNotNull($notice);
        $this->assertStringContainsString('24 h avant la prise en charge', $notice['message']);
    }

    // ------------------------------------------------------ unpaid release

    public function test_unpaid_card_bookings_are_released_after_the_ttl_only(): void
    {
        config(['lcp.vtc.pending_payment_ttl_minutes' => 60]);
        $this->travelTo(now()->setTime(10, 0));

        $this->book($this->quote(), 'card')->assertOk();
        $card = VtcRide::firstOrFail();
        $cash = $this->cashRide();

        $this->travelTo(now()->addMinutes(59));
        $this->artisan('vtc:process-rides')->assertSuccessful();
        $this->assertEquals('pending_payment', $card->fresh()->status);

        $this->travelTo(now()->addMinutes(2));
        $this->artisan('vtc:process-rides')->assertSuccessful();

        $this->assertEquals('cancelled_by_admin', $card->fresh()->status);
        $this->assertEquals('awaiting_driver', $cash->fresh()->status);
        $this->assertCount(1, $this->rideMails('cancelled', $this->client->email));
    }

    public function test_a_paid_card_booking_is_not_released(): void
    {
        $this->travelTo(now()->setTime(10, 0));
        $this->book($this->quote(), 'card')->assertOk();
        $ride = VtcRide::firstOrFail();
        $this->actingAs($this->client, 'api')->postJson("/api/vtc/rides/{$ride->uuid}/checkout", [
            'success_url' => 'https://app.test/ok', 'cancel_url' => 'https://app.test/ko',
        ])->assertOk();
        $this->stripe->payment_status = 'paid';
        $this->actingAs($this->client, 'api')->getJson('/api/vtc/payments/verify?session_id=cs_test_fake_1')->assertOk();

        $this->travelTo(now()->addHours(3));
        $this->artisan('vtc:process-rides')->assertSuccessful();

        $this->assertEquals('awaiting_driver', $ride->fresh()->status);
    }

    // ------------------------------------------------------------ T-24 h

    public function test_driver_and_client_details_go_out_at_t_minus_24h_only(): void
    {
        $this->travelTo(now()->setTime(8, 0));
        $ride = $this->cashRide(['scheduled_at' => now()->addDays(3)->toIso8601String()]);
        $driver = $this->driver();
        $this->claim($driver, $ride);

        // Assigned, but 3 days out: assignment notice only, no contacts yet.
        $this->assertCount(0, $this->rideMails('driver_details', $this->client->email));
        $this->assertCount(0, $this->rideMails('client_details', $driver->email));
        $this->actingAs($this->client, 'api')->getJson("/api/vtc/rides/{$ride->uuid}")
            ->assertOk()
            ->assertJsonMissingPath('data.driver.phone')
            ->assertJsonMissingPath('data.vehicle.license_plate');

        // 24 h 30 before pickup: still nothing.
        $this->travelTo($ride->scheduled_at->copy()->subHours(24)->subMinutes(30));
        $this->artisan('vtc:process-rides')->assertSuccessful();
        $this->assertCount(0, $this->rideMails('driver_details', $this->client->email));

        // 23 h 55 before pickup: both get the other's details.
        $this->travelTo($ride->scheduled_at->copy()->subHours(23)->subMinutes(55));
        $this->artisan('vtc:process-rides')->assertSuccessful();
        $this->assertCount(1, $this->rideMails('driver_details', $this->client->email));
        $this->assertCount(1, $this->rideMails('client_details', $driver->email));
        $this->assertNotNull($ride->fresh()->details_sent_at);

        // The client now sees the driver, vehicle and plate.
        $this->actingAs($this->client, 'api')->getJson("/api/vtc/rides/{$ride->uuid}")
            ->assertOk()
            ->assertJsonPath('data.driver.phone', '+33 6 12 34 56 78')
            ->assertJsonPath('data.vehicle.license_plate', 'AB-123-CD');

        // A repeated run does not send them again.
        $this->artisan('vtc:process-rides')->assertSuccessful();
        $this->assertCount(1, $this->rideMails('driver_details', $this->client->email));
        $this->assertCount(1, $this->rideMails('client_details', $driver->email));
    }

    public function test_booked_less_than_24h_ahead_details_are_sent_on_assignment(): void
    {
        $this->travelTo(now()->setTime(8, 0));
        $ride = $this->cashRide(['scheduled_at' => now()->addHours(10)->toIso8601String()]);
        $driver = $this->driver();

        $this->claim($driver, $ride);

        $this->assertCount(1, $this->rideMails('driver_details', $this->client->email));
        $this->assertCount(1, $this->rideMails('client_details', $driver->email));
        $this->assertNotNull($ride->fresh()->details_sent_at);
    }

    // ------------------------------------------------------------ T-12 h

    public function test_reminder_goes_to_client_and_driver_at_t_minus_12h_once(): void
    {
        $this->travelTo(now()->setTime(8, 0));
        $ride = $this->cashRide(['scheduled_at' => now()->addDays(2)->toIso8601String()]);
        $driver = $this->driver();
        $this->claim($driver, $ride);

        $this->travelTo($ride->scheduled_at->copy()->subHours(13));
        $this->artisan('vtc:process-rides')->assertSuccessful();
        $this->assertCount(0, $this->rideMails('reminder', $this->client->email));

        $this->travelTo($ride->scheduled_at->copy()->subHours(11)->subMinutes(55));
        $this->artisan('vtc:process-rides')->assertSuccessful();
        $this->assertCount(1, $this->rideMails('reminder', $this->client->email));
        $this->assertCount(1, $this->rideMails('reminder', $driver->email));
        // Nobody to escalate: a driver is assigned.
        $this->assertCount(0, $this->adminAlerts('vtc_no_driver'));

        $this->artisan('vtc:process-rides')->assertSuccessful();
        $this->assertCount(1, $this->rideMails('reminder', $this->client->email));
    }

    public function test_admin_is_alerted_once_when_no_driver_at_t_minus_12h(): void
    {
        $this->travelTo(now()->setTime(8, 0));
        $ride = $this->cashRide(['scheduled_at' => now()->addDays(2)->toIso8601String()]);

        $this->travelTo($ride->scheduled_at->copy()->subHours(13));
        $this->artisan('vtc:process-rides')->assertSuccessful();
        $this->assertCount(0, $this->adminAlerts('vtc_no_driver'));

        $this->travelTo($ride->scheduled_at->copy()->subHours(11)->subMinutes(55));
        $this->artisan('vtc:process-rides')->assertSuccessful();

        $alerts = $this->adminAlerts('vtc_no_driver');
        $this->assertCount(1, $alerts);
        $this->assertSame($ride->booking_reference, $alerts->first()->details['Référence']);
        $this->assertTrue($alerts->first()->hasTo($this->admin->email));
        // The client is not sent a "reminder" for a ride nobody is driving.
        $this->assertCount(0, $this->rideMails('reminder', $this->client->email));

        $this->artisan('vtc:process-rides')->assertSuccessful();
        $this->assertCount(1, $this->adminAlerts('vtc_no_driver'));
    }

    // ------------------------------------------------ review fixes

    private function checkoutFor(VtcRide $ride)
    {
        return $this->actingAs($this->client, 'api')->postJson("/api/vtc/rides/{$ride->uuid}/checkout", [
            'success_url' => 'https://app.test/ok', 'cancel_url' => 'https://app.test/ko',
        ]);
    }

    public function test_a_booking_paid_at_stripe_but_never_verified_is_confirmed_not_released(): void
    {
        config(['lcp.vtc.pending_payment_ttl_minutes' => 60]);
        $this->travelTo(now()->setTime(10, 0));
        $this->book($this->quote(), 'card')->assertOk();
        $ride = VtcRide::firstOrFail();
        $this->checkoutFor($ride)->assertOk();

        // The client paid, then closed the tab before the redirect: no verify call.
        $this->stripe->payment_status = 'paid';
        $this->travelTo(now()->addHours(2));
        $this->artisan('vtc:process-rides')->assertSuccessful();

        $fresh = $ride->fresh();
        $this->assertEquals('awaiting_driver', $fresh->status);
        $this->assertEquals(60.0, (float) $fresh->amount_paid);
        $this->assertCount(1, $this->rideMails('booking_confirmed', $this->client->email));
        $this->assertCount(0, $this->rideMails('cancelled', $this->client->email));
    }

    public function test_an_abandoned_checkout_is_still_released_after_the_ttl(): void
    {
        config(['lcp.vtc.pending_payment_ttl_minutes' => 60]);
        $this->travelTo(now()->setTime(10, 0));
        $this->book($this->quote(), 'card')->assertOk();
        $ride = VtcRide::firstOrFail();
        $this->checkoutFor($ride)->assertOk();

        $this->stripe->payment_status = 'unpaid';
        $this->travelTo(now()->addHours(2));
        $this->artisan('vtc:process-rides')->assertSuccessful();

        $this->assertEquals('cancelled_by_admin', $ride->fresh()->status);
    }

    public function test_checkout_is_refused_for_a_cash_booking(): void
    {
        $ride = $this->cashRide();

        $this->checkoutFor($ride)->assertStatus(422);
        $this->assertSame([], $this->stripe->requests);
    }

    public function test_checkout_is_refused_once_the_ride_has_started(): void
    {
        $this->book($this->quote(), 'card')->assertOk();
        $ride = VtcRide::firstOrFail();
        $ride->update(['status' => 'in_progress']);

        $this->checkoutFor($ride)->assertStatus(422);
        $this->assertSame([], $this->stripe->requests);
    }

    public function test_repeated_simulations_from_one_email_alert_the_admin_once_but_every_lead_is_kept(): void
    {
        foreach (range(1, 3) as $i) {
            $this->quote(['email' => 'bot@example.com']);
        }
        $this->quote(['email' => 'someone.else@example.com']);

        $this->assertDatabaseCount('vtc_quotes', 4);
        $this->assertCount(2, $this->adminAlerts('vtc_simulation'));
    }
}
