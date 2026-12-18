<?php

namespace Tests\Feature;

use App\Mail\AdminEventMail;
use App\Models\Payment;
use App\Models\Ride;
use App\Models\TripType;
use App\Models\User;
use App\Models\UserType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Stripe webhook for LCP (driver-only) rides: a paid Checkout session counts
 * even if the client never comes back to the site, exactly once.
 */
class StripeWebhookLcpHttpTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_test_secret';

    private const SESSION = 'cs_lcp_test_1';

    private User $client;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.stripe.webhook.secret' => self::SECRET, 'services.stripe.webhook.tolerance' => 300]);
        Mail::fake();

        $type = UserType::firstOrCreate(['name' => 'client'], ['display_name' => 'Client', 'is_admin' => false, 'is_driver' => false]);
        $adminType = UserType::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'is_admin' => true, 'is_driver' => false]);
        User::factory()->create(['user_type_id' => $adminType->id, 'is_active' => true]);
        $this->client = User::factory()->create(['user_type_id' => $type->id, 'is_active' => true]);
    }

    private function ride(string $status = 'pending', float $final = 120.0): Ride
    {
        $trip = TripType::firstOrCreate(['name' => 'Trajet'], ['display_name' => 'Trajet', 'slug' => 'trajet', 'is_active' => true]);

        return Ride::create([
            'uuid' => (string) Str::uuid(),
            'booking_reference' => 'LCP-'.strtoupper(Str::random(6)),
            'customer_id' => $this->client->id,
            'trip_type_id' => $trip->id,
            'pickup_address' => 'Gare de Lyon, Paris', 'pickup_latitude' => 48.8448, 'pickup_longitude' => 2.3735,
            'dropoff_address' => 'CDG', 'dropoff_latitude' => 49.0097, 'dropoff_longitude' => 2.5479,
            'scheduled_at' => now()->addDays(2),
            'status' => $status, 'payment_status' => 'pending', 'payment_type' => 'full', 'payment_channel' => 'card',
            'base_price' => $final, 'total_price' => $final, 'final_price' => $final, 'amount_paid' => 0,
            'passenger_count' => 1, 'has_luggage' => false, 'requires_child_seat' => false, 'is_round_trip' => false,
            'estimated_distance_km' => 30, 'estimated_duration_min' => 40, 'is_hidden_from_users' => false,
        ]);
    }

    private function payment(Ride $ride, float $amount): Payment
    {
        return Payment::create([
            'payable_type' => Ride::class, 'payable_id' => $ride->id, 'user_id' => $this->client->id,
            'amount' => $amount, 'currency' => 'eur', 'status' => 'pending', 'gateway' => 'stripe',
            'metadata' => ['stripe_checkout_session_id' => self::SESSION],
        ]);
    }

    private function deliver(string $type = 'checkout.session.completed', array $session = [])
    {
        $payload = json_encode([
            'id' => 'evt_'.uniqid(), 'object' => 'event', 'type' => $type,
            'data' => ['object' => array_merge(['id' => self::SESSION, 'object' => 'checkout.session', 'mode' => 'payment', 'payment_status' => 'paid'], $session)],
        ]);
        $t = time();
        $sig = hash_hmac('sha256', $t.'.'.$payload, self::SECRET);

        return $this->call('POST', '/api/stripe/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => "t={$t},v1={$sig}",
        ], $payload);
    }

    private function alerts(string $eventType)
    {
        return Mail::queued(AdminEventMail::class)->merge(Mail::sent(AdminEventMail::class))
            ->filter(fn (AdminEventMail $m) => $m->eventType === $eventType);
    }

    public function test_a_paid_session_the_client_never_confirmed_pays_and_confirms_the_ride(): void
    {
        $ride = $this->ride();
        $payment = $this->payment($ride, 120.0);

        $this->deliver()->assertOk();

        $ride->refresh();
        $this->assertSame('succeeded', $payment->fresh()->status);
        $this->assertEquals(120.0, (float) $ride->amount_paid);
        $this->assertSame('paid', $ride->payment_status);
        $this->assertSame('confirmed', $ride->status);
        $this->assertCount(1, $this->alerts('payment_received'));
    }

    public function test_a_replayed_event_counts_the_money_once(): void
    {
        $ride = $this->ride();
        $this->payment($ride, 120.0);

        $this->deliver()->assertOk();
        $this->deliver()->assertOk();
        $this->deliver('checkout.session.async_payment_succeeded')->assertOk();

        $this->assertEquals(120.0, (float) $ride->fresh()->amount_paid);
        $this->assertCount(1, $this->alerts('payment_received'));
    }

    public function test_a_deposit_leaves_the_ride_partly_paid_but_confirmed(): void
    {
        $ride = $this->ride();
        $this->payment($ride, 40.0);

        $this->deliver()->assertOk();

        $ride->refresh();
        $this->assertEquals(40.0, (float) $ride->amount_paid);
        $this->assertSame('authorized', $ride->payment_status);
        $this->assertSame('confirmed', $ride->status);
    }

    public function test_an_unpaid_or_setup_session_changes_nothing(): void
    {
        $ride = $this->ride();
        $payment = $this->payment($ride, 120.0);

        $this->deliver('checkout.session.completed', ['payment_status' => 'unpaid'])->assertOk();
        $this->deliver('checkout.session.completed', ['mode' => 'setup'])->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertEquals(0.0, (float) $ride->fresh()->amount_paid);
    }

    public function test_a_payment_on_an_already_cancelled_ride_alerts_the_admin(): void
    {
        $ride = $this->ride('cancelled_by_admin');
        $this->payment($ride, 120.0);

        $this->deliver()->assertOk();

        $this->assertSame('cancelled_by_admin', $ride->fresh()->status);
        $this->assertEquals(120.0, (float) $ride->fresh()->amount_paid);
        $this->assertCount(1, $this->alerts('payment_on_cancelled_ride'));
    }

    public function test_an_unknown_session_is_acknowledged(): void
    {
        $this->deliver('checkout.session.completed', ['id' => 'cs_nobody'])->assertOk();
    }
}
