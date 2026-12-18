<?php

namespace Tests\Feature\Vtc;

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
 * Paying again must not leave an earlier Checkout session payable: a client
 * who pays on two tabs would be charged twice. Earlier sessions are looked up
 * at Stripe — paid ones are applied, open ones are expired.
 */
class VtcCheckoutSessionReuseHttpTest extends TestCase
{
    use RefreshDatabase;

    private User $client;

    private VtcCategory $eco;

    /** Fake Stripe: sessions by id => [status, payment_status]; every call is logged. */
    private object $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config([
            'lcp.vtc.enabled' => true, 'lcp.vtc.require_card_on_file' => false, 'lcp.notifications.admin_email' => null,
            'services.stripe.secret' => 'sk_test_fake', 'services.stripe.test_secret' => 'sk_test_fake',
        ]);
        Prix::create(['montant' => 2.50, 'is_active' => true]);
        $this->eco = VtcCategory::create(['code' => 'eco', 'name' => 'Eco', 'max_passengers' => 4, 'max_luggage' => 3]);
        VtcPricingRule::create(['vtc_category_id' => $this->eco->id, 'multiplier' => 1.00]);

        $clientType = UserType::firstOrCreate(['name' => 'client'], ['display_name' => 'Client', 'is_admin' => false]);
        $adminType = UserType::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'is_admin' => true]);
        User::factory()->create(['user_type_id' => $adminType->id]);
        $this->client = User::factory()->create([
            'user_type_id' => $clientType->id, 'address' => '10 rue de Paris', 'postal_code' => '75001', 'city' => 'Paris', 'country' => 'France',
        ]);
        $this->mock(LocationService::class, function (MockInterface $mock) {
            $mock->shouldReceive('routeDistance')->andReturn(['distance_km' => 20.0, 'duration_minutes' => 30, 'source' => 'osrm']);
        });

        $this->stripe = new class implements ClientInterface
        {
            public array $sessions = [];

            public array $log = [];

            public bool $down = false;

            private int $n = 0;

            public function request($method, $absUrl, $headers, $params, $hasFile)
            {
                $path = parse_url($absUrl, PHP_URL_PATH);
                $this->log[] = strtoupper($method).' '.$path;

                if ($this->down && strtoupper($method) === 'GET') {
                    return [json_encode(['error' => ['message' => 'down']]), 500, []];
                }

                if (preg_match('#/v1/checkout/sessions/([^/]+)/expire$#', $path, $m)) {
                    $this->sessions[$m[1]]['status'] = 'expired';

                    return [json_encode($this->body($m[1])), 200, []];
                }
                if (preg_match('#/v1/checkout/sessions/([^/]+)$#', $path, $m)) {
                    return [json_encode($this->body($m[1])), 200, []];
                }
                // POST /v1/checkout/sessions
                $id = 'cs_new_'.(++$this->n);
                $this->sessions[$id] = ['status' => 'open', 'payment_status' => 'unpaid'];

                return [json_encode($this->body($id)), 200, []];
            }

            public function body(string $id): array
            {
                return ['id' => $id, 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.test/pay/'.$id] + $this->sessions[$id];
            }

            public function count(string $needle): int
            {
                return count(array_filter($this->log, fn ($l) => str_contains($l, $needle)));
            }
        };
        ApiRequestor::setHttpClient($this->stripe);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        parent::tearDown();
    }

    private function cardRide(): VtcRide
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

        return VtcRide::latest('id')->firstOrFail();
    }

    private function checkout(VtcRide $ride)
    {
        return $this->actingAs($this->client, 'api')->postJson("/api/vtc/rides/{$ride->uuid}/checkout", [
            'success_url' => 'https://app.test/ok', 'cancel_url' => 'https://app.test/ko',
        ]);
    }

    public function test_a_second_checkout_expires_the_first_open_session_and_keeps_one_pending_payment(): void
    {
        $ride = $this->cardRide();

        $first = $this->checkout($ride)->assertOk()->json('data.session_id');
        $second = $this->checkout($ride)->assertOk()->json('data.session_id');

        $this->assertNotSame($first, $second);
        $this->assertSame('expired', $this->stripe->sessions[$first]['status'], 'the first session can no longer be paid');
        $this->assertSame('open', $this->stripe->sessions[$second]['status']);

        $payments = Payment::where('payable_id', $ride->id)->orderBy('id')->get();
        $this->assertSame(['cancelled', 'pending'], $payments->pluck('status')->all());
        $this->assertSame($second, $payments->last()->metadata['stripe_checkout_session_id']);
    }

    public function test_when_the_first_session_was_already_paid_no_second_one_is_opened(): void
    {
        $ride = $this->cardRide();
        $first = $this->checkout($ride)->assertOk()->json('data.session_id');
        $this->stripe->sessions[$first] = ['status' => 'complete', 'payment_status' => 'paid'];
        $creates = $this->stripe->count('POST /v1/checkout/sessions');

        $this->checkout($ride)->assertStatus(422)->assertJsonPath('success', false);

        $this->assertSame($creates, $this->stripe->count('POST /v1/checkout/sessions'), 'no new session');
        $this->assertSame('awaiting_driver', $ride->fresh()->status, 'the paid session was applied');
        $this->assertSame(1, Payment::where('payable_id', $ride->id)->count());
        $this->assertSame('succeeded', Payment::where('payable_id', $ride->id)->value('status'));
    }

    public function test_if_stripe_cannot_be_asked_about_the_earlier_session_nothing_new_is_opened(): void
    {
        $ride = $this->cardRide();
        $this->checkout($ride)->assertOk();
        $this->stripe->down = true;
        $creates = $this->stripe->count('POST /v1/checkout/sessions');

        $this->checkout($ride)->assertStatus(500);

        $this->assertSame($creates, $this->stripe->count('POST /v1/checkout/sessions'));
        $this->assertSame(1, Payment::where('payable_id', $ride->id)->count());
        $this->assertSame('pending', Payment::where('payable_id', $ride->id)->value('status'));
    }
}
