<?php

namespace Tests\Feature;

use App\Models\Prix;
use App\Models\RetourChauffeur;
use App\Services\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PricingServiceRoundTripTest extends TestCase
{
    use RefreshDatabase;

    private PricingService $pricingService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pricingService = app(PricingService::class);

        // Seed base rate and return fee
        Prix::create([
            'montant' => 2.00,
            'is_active' => true,
        ]);

        RetourChauffeur::create([
            'montant' => 50.00,
            'is_active' => true,
        ]);
    }

    public function test_one_way_pricing_includes_return_fee_and_no_round_trip_discount(): void
    {
        // 100 km one-way:
        // basePrice = 100 * 2.00 = 200.00
        // returnFee = 50.00
        // subtotal = 250.00
        // round_trip_discount = 0
        // VAT 20% = 50.00
        // final_total = 300.00
        $pricing = $this->pricingService->calculate(
            distanceKm: 100.0,
            isRoundTrip: false,
        );

        $this->assertEquals(100.0, $pricing['distance_km']);
        $this->assertEquals(200.0, $pricing['base_price']);
        $this->assertEquals(50.0, $pricing['return_fee']);
        $this->assertEquals(0.0, $pricing['round_trip_discount']);
        $this->assertEquals(250.0, $pricing['subtotal_after_discounts']);
        $this->assertEquals(50.0, $pricing['tax_amount']);
        $this->assertEquals(300.0, $pricing['final_total']);
    }

    public function test_round_trip_pricing_includes_return_fee_and_applies_20_percent_discount_before_vat(): void
    {
        // 100 km each way -> 200 km round trip:
        // basePrice = 200 * 2.00 = 400.00
        // returnFee = 50.00 (included!)
        // baseWithReturn = 450.00
        // roundTripDiscount (20%) = 450.00 * 0.20 = 90.00
        // baseAfterRoundTrip = 450.00 - 90.00 = 360.00
        // surcharges = 0
        // subtotalAfterDiscounts = 360.00
        // VAT 20% = 72.00
        // final_total = 432.00
        $pricing = $this->pricingService->calculate(
            distanceKm: 200.0,
            isRoundTrip: true,
        );

        $this->assertEquals(200.0, $pricing['distance_km']);
        $this->assertEquals(400.0, $pricing['base_price']);
        $this->assertEquals(50.0, $pricing['return_fee']);
        $this->assertEquals(90.0, $pricing['round_trip_discount']);
        $this->assertEquals(450.0, $pricing['subtotal']); // gross subtotal
        $this->assertEquals(360.0, $pricing['subtotal_after_discounts']);
        $this->assertEquals(72.0, $pricing['tax_amount']);
        $this->assertEquals(432.0, $pricing['final_total']);
    }

    public function test_round_trip_pricing_with_long_distance_surcharge(): void
    {
        // 400 km each way -> 800 km round trip (>= 700km triggers 25% surcharge):
        // basePrice = 800 * 2.00 = 1600.00
        // returnFee = 50.00
        // baseWithReturn = 1650.00
        // roundTripDiscount (20%) = 1650.00 * 0.20 = 330.00
        // baseAfterRoundTrip = 1320.00
        // longDistanceSurcharge (25% on 1600.00) = 400.00
        // subtotalAfterDiscounts = 1320.00 + 400.00 = 1720.00
        // VAT 20% = 1720.00 * 0.20 = 344.00
        // final_total = 2064.00
        $pricing = $this->pricingService->calculate(
            distanceKm: 800.0,
            isRoundTrip: true,
        );

        $this->assertEquals(800.0, $pricing['distance_km']);
        $this->assertEquals(1600.0, $pricing['base_price']);
        $this->assertEquals(50.0, $pricing['return_fee']);
        $this->assertEquals(330.0, $pricing['round_trip_discount']);
        $this->assertEquals(400.0, $pricing['total_surcharges']);
        $this->assertEquals(1720.0, $pricing['subtotal_after_discounts']);
        $this->assertEquals(344.0, $pricing['tax_amount']);
        $this->assertEquals(2064.0, $pricing['final_total']);
    }

    public function test_round_trip_pricing_with_custom_rate_and_custom_return_fee_and_manual_discount(): void
    {
        // Custom rate = 3.00, custom return fee = 100.00, manual discount = 50.00
        // 100 km round trip:
        // basePrice = 100 * 3.00 = 300.00
        // returnFee = 100.00
        // baseWithReturn = 400.00
        // roundTripDiscount = 400.00 * 0.20 = 80.00
        // baseAfterRoundTrip = 320.00
        // manual discount = 50.00
        // subtotalAfterDiscounts = 320.00 - 50.00 = 270.00
        // VAT 20% = 54.00
        // final_total = 324.00
        $pricing = $this->pricingService->calculate(
            distanceKm: 100.0,
            isRoundTrip: true,
            options: [
                'custom_rate_per_km' => 3.00,
                'custom_return_fee' => 100.00,
                'custom_discount_amount' => 50.00,
                'discount_authorized_by' => 'Direction',
            ],
        );

        $this->assertEquals(300.0, $pricing['base_price']);
        $this->assertEquals(100.0, $pricing['return_fee']);
        $this->assertEquals(80.0, $pricing['round_trip_discount']);
        $this->assertEquals(130.0, $pricing['total_discounts']); // 80 + 50
        $this->assertEquals(270.0, $pricing['subtotal_after_discounts']);
        $this->assertEquals(54.0, $pricing['tax_amount']);
        $this->assertEquals(324.0, $pricing['final_total']);
    }
}
