<?php

namespace Tests\Feature\Vtc;

use App\Models\Prix;
use App\Models\VtcCategory;
use App\Models\VtcPricingRule;
use App\Services\LocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

class VtcQuoteApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['lcp.vtc.enabled' => true]);
        Prix::create(['montant' => 2.50, 'is_active' => true]);

        foreach ([['eco', 4, 3, 1.00], ['van', 6, 7, 1.50]] as $i => [$code, $pax, $bags, $multiplier]) {
            $category = VtcCategory::create([
                'code' => $code,
                'name' => ucfirst($code),
                'max_passengers' => $pax,
                'max_luggage' => $bags,
                'sort_order' => $i,
            ]);
            VtcPricingRule::create(['vtc_category_id' => $category->id, 'multiplier' => $multiplier]);
        }

        // No network in tests: a fixed 20 km / 30 min route.
        $this->mock(LocationService::class, function (MockInterface $mock) {
            $mock->shouldReceive('routeDistance')->andReturn([
                'distance_km' => 20.0,
                'duration_minutes' => 30,
                'source' => 'osrm',
            ]);
        });
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'pickup_address' => '63 Rue des Grandes Carrières, Paris',
            'pickup_latitude' => 48.8925,
            'pickup_longitude' => 2.3300,
            'dropoff_address' => "Place d'Italie, Paris",
            'dropoff_latitude' => 48.8311,
            'dropoff_longitude' => 2.3557,
            'passenger_count' => 2,
            'luggage_cabin' => 1,
            'luggage_hold' => 1,
            'email' => 'client@example.com',
            'phone' => '+33 6 12 34 56 78',
        ], $overrides);
    }

    public function test_routes_are_hidden_while_the_module_is_off(): void
    {
        config(['lcp.vtc.enabled' => false]);

        $this->postJson('/api/vtc/quotes', $this->payload())->assertNotFound();
        $this->getJson('/api/vtc/status')->assertOk()->assertJsonPath('data.enabled', false);
    }

    public function test_guest_simulation_prices_every_category(): void
    {
        $response = $this->postJson('/api/vtc/quotes', $this->payload())->assertOk();

        $response->assertJsonPath('data.ride_type', 'immediate')
            ->assertJsonPath('data.estimated_distance_km', 20)
            ->assertJsonCount(2, 'data.prices');

        // Commission split is never shown to a guest.
        $this->assertArrayNotHasKey('platform_fee_amount', $response->json('data.prices.0'));
        $this->assertEquals(60.00, $response->json('data.prices.0.final_total')); // 20 × 2,50 × 1,00 + 20 %
    }

    public function test_email_and_phone_are_mandatory(): void
    {
        $this->postJson('/api/vtc/quotes', $this->payload(['email' => null, 'phone' => null]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'phone'], 'errors');
    }

    public function test_category_too_small_for_the_party_is_flagged_and_cannot_be_selected(): void
    {
        $quote = $this->postJson('/api/vtc/quotes', $this->payload(['passenger_count' => 5]))->json('data');

        $eco = collect($quote['prices'])->firstWhere('category_code', 'eco');
        $this->assertFalse($eco['available']);

        $ecoUuid = VtcCategory::where('code', 'eco')->value('uuid');
        $this->postJson("/api/vtc/quotes/{$quote['id']}/select", ['category_id' => $ecoUuid])->assertStatus(422);
    }

    public function test_round_trip_bills_both_legs_with_discount(): void
    {
        $quote = $this->postJson('/api/vtc/quotes', $this->payload([
            'scheduled_at' => now()->addDays(2)->setTime(8, 0)->toIso8601String(),
            'return_type' => 'same_day',
            'return_scheduled_at' => now()->addDays(2)->setTime(18, 0)->toIso8601String(),
        ]))->assertOk()->json('data');

        $this->assertEquals('scheduled', $quote['ride_type']);
        $this->assertEquals(40, $quote['estimated_distance_km']);
        // 40 × 2,50 = 100 − 20 % = 80 HT → 96 TTC
        $this->assertEquals(96.00, collect($quote['prices'])->firstWhere('category_code', 'eco')['final_total']);
    }

    public function test_selection_stores_server_price(): void
    {
        $quote = $this->postJson('/api/vtc/quotes', $this->payload())->json('data');
        $vanUuid = VtcCategory::where('code', 'van')->value('uuid');

        $this->postJson("/api/vtc/quotes/{$quote['id']}/select", ['category_id' => $vanUuid])
            ->assertOk()
            ->assertJsonPath('data.selection.category_name', 'Van')
            ->assertJsonPath('data.selection.price', 90); // 20 × 2,50 × 1,50 = 75 HT → 90 TTC
    }
}
