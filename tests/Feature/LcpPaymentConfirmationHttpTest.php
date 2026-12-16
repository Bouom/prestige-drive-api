<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\Ride;
use App\Models\TripType;
use App\Models\User;
use App\Models\UserType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

/**
 * A Stripe payment must be counted on the LCP ride exactly once, however many
 * times the client (or two browser tabs) confirms it.
 */
class LcpPaymentConfirmationHttpTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    private Ride $ride;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['services.stripe.secret' => 'sk_test_fake', 'services.stripe.test_secret' => 'sk_test_fake']);

        ApiRequestor::setHttpClient(new class implements ClientInterface
        {
            public function request($method, $absUrl, $headers, $params, $hasFile)
            {
                $body = str_contains($absUrl, 'checkout/sessions')
                    ? ['id' => 'cs_lcp_1', 'object' => 'checkout.session', 'payment_status' => 'paid']
                    : ['id' => 'pi_lcp_1', 'object' => 'payment_intent', 'status' => 'succeeded'];

                return [json_encode($body), 200, []];
            }
        });

        $type = UserType::firstOrCreate(['name' => 'client'], ['display_name' => 'Client', 'is_admin' => false, 'is_driver' => false]);
        $this->customer = User::factory()->create(['user_type_id' => $type->id, 'is_active' => true]);
        $trip = TripType::firstOrCreate(['name' => 'transfer'], ['display_name' => 'Transfert', 'is_active' => true]);

        $this->ride = Ride::create([
            'uuid' => (string) Str::uuid(), 'booking_reference' => 'LCP-'.strtoupper(Str::random(6)),
            'customer_id' => $this->customer->id, 'trip_type_id' => $trip->id,
            'pickup_address' => 'A', 'pickup_latitude' => 48.84, 'pickup_longitude' => 2.37,
            'dropoff_address' => 'B', 'dropoff_latitude' => 49.0, 'dropoff_longitude' => 2.54,
            'scheduled_at' => now()->addDays(2), 'status' => 'pending', 'payment_status' => 'pending',
            'payment_type' => 'full', 'payment_channel' => 'card',
            'base_price' => 120, 'total_price' => 120, 'final_price' => 120, 'driver_earnings' => 80, 'amount_paid' => 0,
            'passenger_count' => 2, 'has_luggage' => false, 'requires_child_seat' => false, 'is_round_trip' => false,
            'estimated_distance_km' => 30, 'estimated_duration_min' => 45, 'is_hidden_from_users' => false,
        ]);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        parent::tearDown();
    }

    private function payment(array $metadata): Payment
    {
        return Payment::create([
            'payable_type' => Ride::class, 'payable_id' => $this->ride->id, 'user_id' => $this->customer->id,
            'amount' => 120, 'currency' => 'eur', 'status' => 'pending', 'gateway' => 'stripe', 'metadata' => $metadata,
        ]);
    }

    public function test_confirming_the_same_payment_intent_twice_counts_the_money_once(): void
    {
        $this->payment(['stripe_payment_intent_id' => 'pi_lcp_1']);

        $this->actingAs($this->customer, 'api')->postJson('/api/payments/confirm', ['payment_intent_id' => 'pi_lcp_1'])->assertOk();
        $this->actingAs($this->customer, 'api')->postJson('/api/payments/confirm', ['payment_intent_id' => 'pi_lcp_1'])->assertOk();

        $this->assertEquals(120.0, (float) $this->ride->fresh()->amount_paid);
        $this->assertEquals('paid', $this->ride->fresh()->payment_status);
    }

    public function test_verifying_the_same_checkout_session_twice_counts_the_money_once(): void
    {
        $this->payment(['stripe_checkout_session_id' => 'cs_lcp_1']);

        $this->actingAs($this->customer, 'api')->getJson('/api/payments/verify-checkout?session_id=cs_lcp_1')->assertOk();
        $this->actingAs($this->customer, 'api')->getJson('/api/payments/verify-checkout?session_id=cs_lcp_1')->assertOk();

        $this->assertEquals(120.0, (float) $this->ride->fresh()->amount_paid);
    }
}
