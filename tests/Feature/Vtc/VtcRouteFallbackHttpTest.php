<?php

namespace Tests\Feature\Vtc;

use App\Models\Prix;
use App\Models\VtcCategory;
use App\Models\VtcPricingRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A routing outage must not under-price the same journey for the next day:
 * the straight-line fallback is never remembered, only real routes are.
 */
class VtcRouteFallbackHttpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['lcp.vtc.enabled' => true]);
        Prix::create(['montant' => 2.50, 'is_active' => true]);
        $eco = VtcCategory::create(['code' => 'eco', 'name' => 'Eco', 'max_passengers' => 4, 'max_luggage' => 3]);
        VtcPricingRule::create(['vtc_category_id' => $eco->id, 'multiplier' => 1.00]);
    }

    private function simulate(): float
    {
        return (float) $this->postJson('/api/vtc/quotes', [
            'pickup_address' => 'A', 'pickup_latitude' => 48.8925, 'pickup_longitude' => 2.3300,
            'dropoff_address' => 'B', 'dropoff_latitude' => 48.8311, 'dropoff_longitude' => 2.3557,
            'passenger_count' => 1, 'email' => 'client@example.com', 'phone' => '+33 6 12 34 56 78',
        ])->assertOk()->json('data.estimated_distance_km');
    }

    public function test_a_routing_outage_is_not_remembered_for_the_next_simulation(): void
    {
        Http::fake(['router.project-osrm.org/*' => Http::sequence()
            ->push('down', 503)
            ->push(['routes' => [['distance' => 20000, 'duration' => 1800]]], 200), ]);

        $straightLine = $this->simulate();
        $this->assertLessThan(10.0, $straightLine);

        $this->assertEquals(20.0, $this->simulate());
        // A real route is remembered: no third lookup is needed.
        $this->assertEquals(20.0, $this->simulate());
        Http::assertSentCount(2);
    }
}
