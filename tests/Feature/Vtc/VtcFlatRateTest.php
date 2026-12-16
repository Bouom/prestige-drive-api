<?php

namespace Tests\Feature\Vtc;

use App\Models\Prix;
use App\Models\PromoCode;
use App\Models\VtcCategory;
use App\Models\VtcFlatRate;
use App\Models\VtcPriceAdjustment;
use App\Models\VtcPricingRule;
use App\Models\VtcZone;
use App\Services\LocationService;
use App\Services\VtcPricingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

class VtcFlatRateTest extends TestCase
{
    use RefreshDatabase;

    private const RUE_DE_RIVOLI = ['latitude' => 48.8606, 'longitude' => 2.3376, 'address' => 'Rue de Rivoli, 75001 Paris'];

    private const CDG = ['latitude' => 49.0090, 'longitude' => 2.5500, 'address' => 'Terminal 2, 95700 Roissy'];

    private const VERSAILLES = ['latitude' => 48.8049, 'longitude' => 2.1204, 'address' => 'Château, 78000 Versailles'];

    private VtcCategory $eco;

    private VtcCategory $van;

    private VtcFlatRate $rate;

    protected function setUp(): void
    {
        parent::setUp();
        config(['lcp.vtc.enabled' => true, 'lcp.ride.minimum_fare' => 10.00, 'lcp.vtc.included_minutes' => 60]);
        Prix::create(['montant' => 2.50, 'is_active' => true]);

        $this->eco = VtcCategory::create(['code' => 'eco', 'name' => 'Eco', 'max_passengers' => 4, 'max_luggage' => 3]);
        VtcPricingRule::create(['vtc_category_id' => $this->eco->id, 'multiplier' => 1.00]);
        $this->van = VtcCategory::create(['code' => 'van', 'name' => 'Van', 'max_passengers' => 6, 'max_luggage' => 7, 'sort_order' => 2]);
        VtcPricingRule::create(['vtc_category_id' => $this->van->id, 'multiplier' => 1.50]);

        $droite = VtcZone::create(['name' => 'Paris rive droite', 'kind' => 'postal_codes', 'postal_codes' => ['75001', '75008']]);
        $cdg = VtcZone::create(['name' => 'Roissy CDG', 'kind' => 'radius', 'center_latitude' => 49.0097, 'center_longitude' => 2.5479, 'radius_km' => 4]);
        $this->rate = VtcFlatRate::create(['origin_zone_id' => $droite->id, 'destination_zone_id' => $cdg->id, 'price' => 75, 'bidirectional' => true]);

        // Postal codes come from the server lookup: read them off the test addresses.
        $this->mock(LocationService::class, function (MockInterface $mock) {
            $mock->shouldReceive('postalCodeAt')->andReturnUsing(function ($lat, $lng, $address = null) {
                preg_match('/\b(\d{5})\b/', (string) $address, $m);

                return ['postal_code' => $m[1] ?? null, 'country_code' => 'FR'];
            });
            $mock->shouldReceive('routeDistance')->andReturn(['distance_km' => 30.0, 'duration_minutes' => 45, 'source' => 'osrm']);
        });
    }

    private function price(VtcCategory $category, array $from, array $to, array $extra = [], ?string $code = null): array
    {
        return app(VtcPricingService::class)->price($category->load('pricingRule'), array_merge([
            'distance_km' => 30.0, 'duration_minutes' => 45, 'legs' => 1, 'is_round_trip' => false,
            'pickup' => $from, 'dropoff' => $to, 'stops' => [],
            'scheduled_at' => Carbon::parse('2026-12-14 10:00'), // a Monday
        ], $extra), null, null, $code);
    }

    public function test_forfait_is_the_ttc_price_shown_to_the_client(): void
    {
        $pricing = $this->price($this->eco, self::RUE_DE_RIVOLI, self::CDG);

        $this->assertEquals('flat_rate', $pricing['pricing_mode']);
        $this->assertEquals(75.00, $pricing['final_total']);
        $this->assertStringContainsString('Paris rive droite', $pricing['flat_rate']['label']);
    }

    public function test_forfait_works_both_ways_unless_one_way(): void
    {
        $this->assertEquals(75.00, $this->price($this->eco, self::CDG, self::RUE_DE_RIVOLI)['final_total']);

        $this->rate->update(['bidirectional' => false]);
        $this->assertEquals('meter', $this->price($this->eco, self::CDG, self::RUE_DE_RIVOLI)['pricing_mode']);
    }

    public function test_category_follows_its_multiplier_unless_given_its_own_price(): void
    {
        $this->assertEquals(112.50, $this->price($this->van, self::RUE_DE_RIVOLI, self::CDG)['final_total']);

        $this->rate->update(['category_prices' => ['van' => 95]]);
        $this->assertEquals(95.00, $this->price($this->van, self::RUE_DE_RIVOLI, self::CDG)['final_total']);
    }

    public function test_round_trip_forfait_is_twice_the_price_without_discount(): void
    {
        $pricing = $this->price($this->eco, self::RUE_DE_RIVOLI, self::CDG, ['legs' => 2, 'is_round_trip' => true]);

        $this->assertEquals(150.00, $pricing['final_total']);
        $this->assertEmpty(collect($pricing['discounts'])->where('source', 'round_trip_discount'));
    }

    public function test_promo_code_applies_to_forfaits(): void
    {
        PromoCode::create(['code' => 'VTC10', 'discount_type' => 'percentage', 'discount_value' => 10, 'target_type' => 'all', 'service_scope' => 'vtc', 'is_active' => true]);

        $this->assertEquals(67.50, $this->price($this->eco, self::RUE_DE_RIVOLI, self::CDG, [], 'VTC10')['final_total']);
    }

    public function test_outside_any_zone_or_with_an_etape_the_meter_applies(): void
    {
        $this->assertEquals('meter', $this->price($this->eco, self::VERSAILLES, self::CDG)['pricing_mode']);

        $withStop = $this->price($this->eco, self::RUE_DE_RIVOLI, self::CDG, ['stops' => [self::VERSAILLES]]);
        $this->assertEquals('meter', $withStop['pricing_mode']);
    }

    public function test_inactive_or_unpriced_forfaits_are_ignored(): void
    {
        $this->rate->update(['is_active' => false]);
        $this->assertEquals('meter', $this->price($this->eco, self::RUE_DE_RIVOLI, self::CDG)['pricing_mode']);
    }

    public function test_time_and_day_rule_raises_or_lowers_the_price(): void
    {
        VtcPriceAdjustment::create([
            'name' => 'Vendredi soir', 'percent' => 20, 'days' => [5], 'start_time' => '18:00', 'end_time' => '02:00', 'applies_to' => 'all',
        ]);

        $friday = $this->price($this->eco, self::RUE_DE_RIVOLI, self::CDG, ['scheduled_at' => Carbon::parse('2026-12-18 20:00')]);
        $this->assertEquals(90.00, $friday['final_total']);
        $this->assertEquals(20.0, $friday['time_adjustment']['percent']);

        // Past midnight still counts for Friday's evening window.
        $saturdayNight = $this->price($this->eco, self::RUE_DE_RIVOLI, self::CDG, ['scheduled_at' => Carbon::parse('2026-12-19 01:00')]);
        $this->assertEquals(90.00, $saturdayNight['final_total']);

        $monday = $this->price($this->eco, self::RUE_DE_RIVOLI, self::CDG);
        $this->assertEquals(75.00, $monday['final_total']);
        $this->assertNull($monday['time_adjustment']);
    }

    public function test_a_simulation_with_etapes_bills_every_leg(): void
    {
        $quote = $this->postJson('/api/vtc/quotes', [
            'pickup_address' => self::RUE_DE_RIVOLI['address'], 'pickup_latitude' => 48.8606, 'pickup_longitude' => 2.3376,
            'dropoff_address' => self::CDG['address'], 'dropoff_latitude' => 49.0090, 'dropoff_longitude' => 2.5500,
            'stops' => [['address' => self::VERSAILLES['address'], 'latitude' => 48.8049, 'longitude' => 2.1204]],
            'passenger_count' => 1, 'email' => 'client@example.com', 'phone' => '+33 6 00 00 00 00',
        ])->assertOk()->json('data');

        // Two legs of 30 km each (mocked route), billed on the meter.
        $this->assertEquals(60, $quote['estimated_distance_km']);
        $this->assertCount(1, $quote['stops']);
        $this->assertEquals('meter', $quote['prices'][0]['pricing_mode']);
    }
}
