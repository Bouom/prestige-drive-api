<?php

namespace Tests\Feature\Vtc;

use App\Mail\AdminEventMail;
use App\Mail\VtcRideMail;
use App\Models\Payment;
use App\Models\Prix;
use App\Models\User;
use App\Models\UserType;
use App\Models\VtcCategory;
use App\Models\VtcPricingRule;
use App\Models\VtcRide;
use App\Services\LocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Mockery\MockInterface;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

/**
 * Stripe webhook (checkout.session.completed): a card payment must count even
 * when the client never comes back to the site. Everything goes through
 * POST /api/stripe/webhook with a genuinely signed payload; Stripe's own API
 * is a fake HTTP client (the webhook itself never calls it).
 */
class StripeWebhookHttpTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_test_secret';

    public const SESSION = 'cs_test_fake_1';

    private User $client;

    private VtcCategory $eco;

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
            'services.stripe.webhook.secret' => self::SECRET,
            'services.stripe.webhook.tolerance' => 300,
        ]);
        Prix::create(['montant' => 2.50, 'is_active' => true]);

        $this->eco = VtcCategory::create(['code' => 'eco', 'name' => 'Eco', 'max_passengers' => 4, 'max_luggage' => 3]);
        VtcPricingRule::create(['vtc_category_id' => $this->eco->id, 'multiplier' => 1.00]);

        $clientType = UserType::firstOrCreate(['name' => 'client'], ['display_name' => 'Client', 'is_admin' => false]);
        $adminType = UserType::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'is_admin' => true]);
        User::factory()->create(['user_type_id' => $adminType->id]);

        $this->client = User::factory()->create([
            'user_type_id' => $clientType->id,
            'address' => '10 rue de Paris', 'postal_code' => '75001', 'city' => 'Paris', 'country' => 'France',
        ]);

        $this->mock(LocationService::class, function (MockInterface $mock) {
            $mock->shouldReceive('routeDistance')->andReturn(['distance_km' => 20.0, 'duration_minutes' => 30, 'source' => 'osrm']);
        });

        // Checkout creation talks to Stripe: a fake client answers with a fixed session id.
        ApiRequestor::setHttpClient(new class implements ClientInterface
        {
            public function request($method, $absUrl, $headers, $params, $hasFile)
            {
                return [json_encode([
                    'id' => StripeWebhookHttpTest::SESSION,
                    'object' => 'checkout.session',
                    'url' => 'https://checkout.stripe.test/pay/'.StripeWebhookHttpTest::SESSION,
                    'payment_status' => 'unpaid',
                ]), 200, []];
            }
        });
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        parent::tearDown();
    }

    /** A card booking waiting for payment, with its Checkout session opened. */
    private function pendingCardRide(): VtcRide
    {
        $quote = $this->postJson('/api/vtc/quotes', [
            'pickup_address' => 'A', 'pickup_latitude' => 48.89, 'pickup_longitude' => 2.33,
            'dropoff_address' => 'B', 'dropoff_latitude' => 48.83, 'dropoff_longitude' => 2.35,
            'scheduled_at' => now()->addDays(2)->toIso8601String(),
            'passenger_count' => 1, 'email' => 'guest@example.com', 'phone' => '+33 6 00 00 00 00',
        ])->assertOk()->json('data');
        $this->postJson("/api/vtc/quotes/{$quote['id']}/select", ['category_id' => $this->eco->uuid])->assertOk();

        $this->actingAs($this->client, 'api')->postJson('/api/vtc/rides', [
            'quote_id' => $quote['id'], 'payment_channel' => 'card', 'accept_terms' => true,
        ])->assertOk();
        $ride = VtcRide::latest('id')->firstOrFail();

        $this->actingAs($this->client, 'api')->postJson("/api/vtc/rides/{$ride->uuid}/checkout", [
            'success_url' => 'https://app.test/ok', 'cancel_url' => 'https://app.test/ko',
        ])->assertOk();

        return $ride->fresh();
    }

    private function event(string $type = 'checkout.session.completed', array $session = []): array
    {
        return [
            'id' => 'evt_'.uniqid(),
            'object' => 'event',
            'type' => $type,
            'data' => ['object' => array_merge([
                'id' => self::SESSION,
                'object' => 'checkout.session',
                'mode' => 'payment',
                'payment_status' => 'paid',
            ], $session)],
        ];
    }

    private function signedHeader(string $payload, ?string $secret = null, ?int $timestamp = null): array
    {
        $timestamp ??= time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, $secret ?? self::SECRET);

        return ['Stripe-Signature' => "t={$timestamp},v1={$signature}"];
    }

    private function deliver(array $event, ?array $headers = null)
    {
        $payload = json_encode($event);

        return $this->call(
            'POST', '/api/stripe/webhook', [], [], [], $this->transform($headers ?? $this->signedHeader($payload)),
            $payload
        );
    }

    private function transform(array $headers): array
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $server;
    }

    private function adminAlerts(string $eventType)
    {
        return Mail::queued(AdminEventMail::class)->merge(Mail::sent(AdminEventMail::class))
            ->filter(fn (AdminEventMail $m) => $m->eventType === $eventType);
    }

    public function test_a_payment_the_client_never_confirmed_makes_the_booking_firm(): void
    {
        $ride = $this->pendingCardRide();
        $this->assertSame('pending_payment', $ride->status);

        $this->deliver($this->event())->assertOk();

        $ride->refresh();
        $this->assertSame('awaiting_driver', $ride->status);
        $this->assertSame('paid', $ride->payment_status);
        $this->assertEquals($ride->final_price, $ride->amount_paid);
        $this->assertSame('succeeded', Payment::where('payable_id', $ride->id)->value('status'));

        $confirmations = Mail::queued(VtcRideMail::class)->merge(Mail::sent(VtcRideMail::class))
            ->filter(fn (VtcRideMail $m) => $m->hasTo($this->client->email));
        $this->assertCount(1, $confirmations);
    }

    public function test_the_unpaid_release_job_then_leaves_the_paid_ride_alone(): void
    {
        $ride = $this->pendingCardRide();
        $this->deliver($this->event())->assertOk();

        $this->travel(3)->hours();
        $this->artisan('vtc:process-rides')->assertSuccessful();

        $this->assertSame('awaiting_driver', $ride->fresh()->status);
    }

    public function test_replaying_the_same_event_counts_the_money_once(): void
    {
        $ride = $this->pendingCardRide();
        $event = $this->event();

        $this->deliver($event)->assertOk();
        $paid = $ride->fresh()->amount_paid;
        $this->deliver($event)->assertOk();

        $this->assertEquals($paid, $ride->fresh()->amount_paid);
        $this->assertSame(1, Payment::where('payable_id', $ride->id)->where('status', 'succeeded')->count());
        $confirmations = Mail::queued(VtcRideMail::class)->merge(Mail::sent(VtcRideMail::class))
            ->filter(fn (VtcRideMail $m) => $m->hasTo($this->client->email));
        $this->assertCount(1, $confirmations);
    }

    public function test_it_does_not_double_count_after_the_browser_already_confirmed(): void
    {
        $ride = $this->pendingCardRide();
        $this->deliver($this->event())->assertOk();
        $paid = $ride->fresh()->amount_paid;

        // The client's browser returns afterwards (Stripe fake reports "paid").
        ApiRequestor::setHttpClient(new class implements ClientInterface
        {
            public function request($method, $absUrl, $headers, $params, $hasFile)
            {
                return [json_encode(['id' => StripeWebhookHttpTest::SESSION, 'object' => 'checkout.session', 'payment_status' => 'paid']), 200, []];
            }
        });
        $this->actingAs($this->client, 'api')
            ->getJson('/api/vtc/payments/verify?session_id='.self::SESSION)
            ->assertOk();

        $this->assertEquals($paid, $ride->fresh()->amount_paid);
    }

    public function test_a_late_payment_is_accepted_through_the_async_event_too(): void
    {
        $ride = $this->pendingCardRide();

        $this->deliver($this->event('checkout.session.async_payment_succeeded'))->assertOk();

        $this->assertSame('awaiting_driver', $ride->fresh()->status);
    }

    public function test_an_unpaid_session_changes_nothing(): void
    {
        $ride = $this->pendingCardRide();

        $this->deliver($this->event('checkout.session.completed', ['payment_status' => 'unpaid']))->assertOk();

        $this->assertSame('pending_payment', $ride->fresh()->status);
        $this->assertSame('pending', Payment::where('payable_id', $ride->id)->value('status'));
    }

    public function test_a_bad_signature_is_refused_and_nothing_is_applied(): void
    {
        $ride = $this->pendingCardRide();
        $event = $this->event();
        $payload = json_encode($event);

        $this->deliver($event, $this->signedHeader($payload, 'whsec_wrong'))->assertStatus(400);

        $this->assertSame('pending_payment', $ride->fresh()->status);
    }

    public function test_a_missing_signature_is_refused(): void
    {
        $this->deliver($this->event(), [])->assertStatus(400);
    }

    public function test_an_old_signed_payload_is_refused(): void
    {
        $ride = $this->pendingCardRide();
        $event = $this->event();
        $payload = json_encode($event);

        $this->deliver($event, $this->signedHeader($payload, null, time() - 3600))->assertStatus(400);

        $this->assertSame('pending_payment', $ride->fresh()->status);
    }

    public function test_a_tampered_body_is_refused(): void
    {
        $ride = $this->pendingCardRide();
        $payload = json_encode($this->event());
        $headers = $this->signedHeader($payload);
        $tampered = str_replace('"paid"', '"paid" ', $payload);

        $this->call('POST', '/api/stripe/webhook', [], [], [], $this->transform($headers), $tampered)->assertStatus(400);

        $this->assertSame('pending_payment', $ride->fresh()->status);
    }

    public function test_without_a_configured_secret_the_endpoint_refuses_everything(): void
    {
        config(['services.stripe.webhook.secret' => null]);
        $ride = $this->pendingCardRide();

        $this->deliver($this->event())->assertStatus(503);

        $this->assertSame('pending_payment', $ride->fresh()->status);
    }

    public function test_unrelated_events_and_unknown_sessions_are_acknowledged_and_ignored(): void
    {
        $ride = $this->pendingCardRide();

        $this->deliver($this->event('customer.created'))->assertOk();
        $this->deliver($this->event('checkout.session.completed', ['id' => 'cs_unknown']))->assertOk();
        $this->deliver($this->event('checkout.session.completed', ['mode' => 'setup']))->assertOk();

        $this->assertSame('pending_payment', $ride->fresh()->status);
    }

    public function test_a_payment_that_arrives_after_the_booking_was_cancelled_alerts_the_admin(): void
    {
        $ride = $this->pendingCardRide();
        $ride->transitionTo('cancelled_by_admin', 'Impayée', null, ['cancelled_at' => now()]);

        $this->deliver($this->event())->assertOk();

        $ride->refresh();
        $this->assertSame('cancelled_by_admin', $ride->status);
        $this->assertSame('succeeded', Payment::where('payable_id', $ride->id)->value('status'));
        $this->assertCount(1, $this->adminAlerts('vtc_payment_on_cancelled_ride'));
    }

    public function test_an_lcp_payment_session_is_not_touched(): void
    {
        $lcp = Payment::create([
            'payable_type' => \App\Models\Ride::class,
            'payable_id' => 999999,
            'user_id' => $this->client->id,
            'amount' => 50, 'currency' => 'eur', 'status' => 'pending', 'gateway' => 'stripe',
            'metadata' => ['stripe_checkout_session_id' => 'cs_lcp_1'],
        ]);

        $this->deliver($this->event('checkout.session.completed', ['id' => 'cs_lcp_1']))->assertOk();

        $this->assertSame('pending', $lcp->fresh()->status);
    }

    public function test_the_endpoint_needs_no_login_and_ignores_the_vtc_flag(): void
    {
        config(['lcp.vtc.enabled' => false]);

        $this->deliver($this->event('customer.created'))->assertOk();
    }
}
