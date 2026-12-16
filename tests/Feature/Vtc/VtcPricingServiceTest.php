<?php

namespace Tests\Feature\Vtc;

use App\Models\Prix;
use App\Models\PromoCode;
use App\Models\VehicleBrand;
use App\Models\VtcBrandSupplement;
use App\Models\VtcCategory;
use App\Models\VtcPricingRule;
use App\Services\VtcPricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VtcPricingServiceTest extends TestCase
{
    use RefreshDatabase;

    private VtcPricingService $service;

    private VtcCategory $berline;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'lcp.ride.minimum_fare' => 10.00,
            'lcp.ride.commission_rate' => 33.33,
            'lcp.vtc.included_minutes' => 60,
            'lcp.vtc.rate_per_extra_minute' => 0.03,
            'lcp.vtc.round_trip_discount_percent' => 20.0,
        ]);

        Prix::create(['montant' => 2.50, 'is_active' => true]);

        $this->berline = VtcCategory::create([
            'code' => 'berline',
            'name' => 'Berline',
            'max_passengers' => 4,
            'max_luggage' => 3,
        ]);
        VtcPricingRule::create(['vtc_category_id' => $this->berline->id, 'multiplier' => 1.15]);

        $this->service = app(VtcPricingService::class);
    }

    private function trip(float $km, int $minutes, bool $roundTrip = false): array
    {
        return [
            'distance_km' => $km,
            'duration_minutes' => $minutes,
            'legs' => $roundTrip ? 2 : 1,
            'is_round_trip' => $roundTrip,
        ];
    }

    public function test_rate_follows_active_prix_times_category_multiplier(): void
    {
        // 20 km × 2,50 € × 1,15 = 57,50 € HT, VAT 20 % → 69,00 €
        $pricing = $this->service->price($this->berline, $this->trip(20, 30));

        $this->assertEquals(2.50, $pricing['rate_per_km']);
        $this->assertEquals(57.50, $pricing['fare']);
        $this->assertEquals(0, $pricing['extra_minutes']);
        $this->assertEquals(69.00, $pricing['final_total']);
    }

    public function test_minimum_fare_applies_to_short_trips(): void
    {
        // 0,5 km × 2,50 × 1,15 = 1,44 € → minimum 10 € HT → 12 € TTC
        $pricing = $this->service->price($this->berline, $this->trip(0.5, 3));

        $this->assertTrue($pricing['minimum_fare_applied']);
        $this->assertEquals(10.00, $pricing['fare']);
        $this->assertEquals(12.00, $pricing['final_total']);
    }

    public function test_time_beyond_included_minutes_is_billed(): void
    {
        // 65 min, 60 included → 5 min × 0,03 = 0,15 € (× 1,15)
        $pricing = $this->service->price($this->berline, $this->trip(20, 65));

        $this->assertEquals(5, $pricing['extra_minutes']);
        $this->assertEquals(0.15, $pricing['time_price']);
        $this->assertEquals(round((50 + 0.15) * 1.15, 2), $pricing['fare']);
    }

    public function test_round_trip_gets_twenty_percent_and_included_time_per_leg(): void
    {
        // Both legs billed: 40 km, 100 min, 120 min included → no extra time.
        $pricing = $this->service->price($this->berline, $this->trip(40, 100, roundTrip: true));

        $this->assertEquals(0, $pricing['extra_minutes']);
        $this->assertEquals(115.00, $pricing['subtotal']);                 // 40 × 2,50 × 1,15
        $this->assertEquals(92.00, $pricing['subtotal_after_discounts']);  // −20 %
        $this->assertEquals('round_trip_discount', $pricing['discounts'][0]['source']);
    }

    public function test_brand_supplement_is_added_only_when_active(): void
    {
        $brand = VehicleBrand::create(['name' => 'Tesla', 'slug' => 'tesla', 'is_active' => true]);
        $supplement = VtcBrandSupplement::create([
            'vtc_category_id' => $this->berline->id,
            'vehicle_brand_id' => $brand->id,
            'amount' => 15.00,
            'is_active' => true,
        ]);

        $with = $this->service->price($this->berline, $this->trip(20, 30), $brand->id);
        $this->assertEquals(15.00, $with['brand_supplement']);
        $this->assertEquals(72.50, $with['subtotal']);

        $supplement->update(['is_active' => false]);
        $without = $this->service->price($this->berline, $this->trip(20, 30), $brand->id);
        $this->assertEquals(0.00, $without['brand_supplement']);
    }

    public function test_commission_is_one_third_of_the_client_price(): void
    {
        $pricing = $this->service->price($this->berline, $this->trip(20, 30));

        $this->assertEqualsWithDelta($pricing['final_total'] * 0.3333, $pricing['platform_fee_amount'], 0.01);
        $this->assertEquals($pricing['final_total'], round($pricing['platform_fee_amount'] + $pricing['driver_earnings'], 2));
    }

    public function test_lcp_only_promo_codes_do_not_apply_to_vtc(): void
    {
        PromoCode::create([
            'code' => 'LCPONLY',
            'discount_type' => 'percentage',
            'discount_value' => 50,
            'target_type' => 'all',
            'service_scope' => 'lcp',
            'is_active' => true,
        ]);
        PromoCode::create([
            'code' => 'VTC10',
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'target_type' => 'all',
            'service_scope' => 'vtc',
            'is_active' => true,
        ]);

        $lcp = $this->service->price($this->berline, $this->trip(20, 30), discountCode: 'LCPONLY');
        $this->assertEquals(0, $lcp['total_discounts']);

        $vtc = $this->service->price($this->berline, $this->trip(20, 30), discountCode: 'vtc10');
        $this->assertEquals(5.75, $vtc['total_discounts']);
    }

    public function test_vtc_promo_codes_do_not_apply_to_lcp(): void
    {
        $code = PromoCode::create([
            'code' => 'VTCONLY',
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'target_type' => 'all',
            'service_scope' => 'vtc',
            'is_active' => true,
        ]);

        $this->assertFalse($code->isApplicableTo(null, null));
        $this->assertTrue($code->isApplicableTo(null, null, 'vtc'));
    }
}
