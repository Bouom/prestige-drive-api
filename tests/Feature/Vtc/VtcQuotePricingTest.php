<?php

namespace Tests\Feature\Vtc;

use App\Models\Prix;
use App\Models\PromoCode;
use App\Models\VehicleBrand;
use App\Models\VtcBrandSupplement;
use App\Models\VtcCategory;
use App\Models\VtcFlatRate;
use App\Models\VtcPriceAdjustment;
use App\Models\VtcPricingRule;
use App\Models\VtcZone;
use App\Services\LocationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Ticket 02: a guest simulates a ride over HTTP and sees correct per-category
 * prices. Expected figures are worked by hand from vtc_spec.md 7.1-7.3b:
 * 20 km x 2.50 EUR/km = 50 HT -> 60 TTC for ECO (minimum fare 10, 60 free minutes).
 */
class VtcQuotePricingTest extends TestCase
{
    use RefreshDatabase;

    private const PARIS = ['lat' => 48.8606, 'lng' => 2.3376, 'address' => 'Rue de Rivoli, 75001 Paris'];

    private const CDG = ['lat' => 49.0090, 'lng' => 2.5500, 'address' => 'Terminal 2, 95700 Roissy'];

    private const VERSAILLES = ['lat' => 48.8049, 'lng' => 2.1204, 'address' => 'Château, 78000 Versailles'];

    private VtcCategory $eco;

    private VtcCategory $van;

    protected function setUp(): void
    {
        parent::setUp();

        config(['lcp.vtc.enabled' => true, 'lcp.ride.minimum_fare' => 10.00, 'lcp.vtc.included_minutes' => 60]);
        Carbon::setTestNow(Carbon::parse('2026-12-14 08:00', 'Europe/Paris')); // a Monday
        Prix::create(['montant' => 2.50, 'is_active' => true]);

        $this->eco = VtcCategory::create(['code' => 'eco', 'name' => 'Eco', 'max_passengers' => 4, 'max_luggage' => 3]);
        VtcPricingRule::create(['vtc_category_id' => $this->eco->id, 'multiplier' => 1.00]);
        $this->van = VtcCategory::create(['code' => 'van', 'name' => 'Van', 'max_passengers' => 6, 'max_luggage' => 7, 'sort_order' => 2]);
        VtcPricingRule::create(['vtc_category_id' => $this->van->id, 'multiplier' => 1.50]);

        $this->mock(LocationService::class, function (MockInterface $mock) {
            $mock->shouldReceive('routeDistance')->andReturn(['distance_km' => 20.0, 'duration_minutes' => 30, 'source' => 'osrm']);
            $mock->shouldReceive('postalCodeAt')->andReturnUsing(function ($lat, $lng, $address = null) {
                preg_match('/\b(\d{5})\b/', (string) $address, $m);

                return ['postal_code' => $m[1] ?? null, 'country_code' => 'FR'];
            });
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function forfait(float $price = 75.0): VtcFlatRate
    {
        $droite = VtcZone::create(['name' => 'Paris rive droite', 'kind' => 'postal_codes', 'postal_codes' => ['75001', '75008']]);
        $cdg = VtcZone::create(['name' => 'Roissy CDG', 'kind' => 'radius', 'center_latitude' => 49.0097, 'center_longitude' => 2.5479, 'radius_km' => 4]);

        return VtcFlatRate::create(['origin_zone_id' => $droite->id, 'destination_zone_id' => $cdg->id, 'price' => $price, 'bidirectional' => true]);
    }

    private function simulate(array $overrides = [], array $from = self::PARIS, array $to = self::VERSAILLES)
    {
        return $this->postJson('/api/vtc/quotes', array_merge([
            'pickup_address' => $from['address'], 'pickup_latitude' => $from['lat'], 'pickup_longitude' => $from['lng'],
            'dropoff_address' => $to['address'], 'dropoff_latitude' => $to['lat'], 'dropoff_longitude' => $to['lng'],
            'scheduled_at' => Carbon::now()->addDay()->setTime(10, 0)->toIso8601String(), // Tuesday 10:00
            'passenger_count' => 2,
            'email' => 'client@example.com',
            'phone' => '+33 6 12 34 56 78',
        ], $overrides));
    }

    private function ecoTotal($response): float
    {
        return (float) collect($response->json('data.prices'))->firstWhere('category_code', 'eco')['final_total'];
    }

    private function at(string $datetime): string
    {
        return Carbon::parse($datetime, 'Europe/Paris')->toIso8601String();
    }

    // --- contact details ---------------------------------------------------

    public function test_simulation_without_email_is_rejected(): void
    {
        $this->simulate(['email' => null])->assertStatus(422)->assertJsonValidationErrors(['email'], 'errors');
        $this->assertDatabaseCount('vtc_quotes', 0);
    }

    public function test_simulation_without_phone_is_rejected(): void
    {
        $this->simulate(['phone' => null])->assertStatus(422)->assertJsonValidationErrors(['phone'], 'errors');
        $this->assertDatabaseCount('vtc_quotes', 0);
    }

    public function test_simulation_with_both_is_stored_for_re_contact(): void
    {
        $this->simulate(['email' => ' Lead@Example.com '])->assertOk();

        $this->assertDatabaseHas('vtc_quotes', ['email' => 'lead@example.com', 'phone' => '+33 6 12 34 56 78']);
    }

    // --- meter price & brand supplement -----------------------------------

    public function test_each_category_gets_its_meter_price_ttc(): void
    {
        $response = $this->simulate()->assertOk();

        $this->assertEquals(60.00, $this->ecoTotal($response));
        $van = collect($response->json('data.prices'))->firstWhere('category_code', 'van');
        $this->assertEquals(90.00, $van['final_total']); // 50 x 1.5 = 75 HT
    }

    public function test_brand_supplement_is_added_to_the_selected_price(): void
    {
        $brand = VehicleBrand::create(['name' => 'Mercedes', 'slug' => 'mercedes', 'is_active' => true]);
        VtcBrandSupplement::create(['vtc_category_id' => $this->eco->id, 'vehicle_brand_id' => $brand->id, 'amount' => 15, 'is_active' => true]);
        $quote = $this->simulate()->json('data');

        $this->postJson("/api/vtc/quotes/{$quote['id']}/select", ['category_id' => $this->eco->uuid, 'vehicle_brand_id' => $brand->id])
            ->assertOk()
            ->assertJsonPath('data.selection.vehicle_brand_name', 'Mercedes')
            ->assertJsonPath('data.selection.price', 78); // (50 + 15) x 1.2
    }

    public function test_brand_without_supplement_for_the_category_is_refused(): void
    {
        $brand = VehicleBrand::create(['name' => 'Tesla', 'slug' => 'tesla', 'is_active' => true]);
        $quote = $this->simulate()->json('data');

        $this->postJson("/api/vtc/quotes/{$quote['id']}/select", ['category_id' => $this->eco->uuid, 'vehicle_brand_id' => $brand->id])
            ->assertStatus(422);
    }

    // --- round trip -------------------------------------------------------

    public function test_same_day_round_trip_gets_twenty_percent_off(): void
    {
        $response = $this->simulate([
            'return_type' => 'same_day',
            'return_scheduled_at' => $this->at('2026-12-15 18:00'),
        ])->assertOk();

        $response->assertJsonPath('data.estimated_distance_km', 40);
        $this->assertEquals(96.00, $this->ecoTotal($response)); // 40 km = 100, -20 % = 80 HT
    }

    public function test_round_trip_discount_also_reduces_the_brand_supplement(): void
    {
        $brand = VehicleBrand::create(['name' => 'Mercedes', 'slug' => 'mercedes', 'is_active' => true]);
        VtcBrandSupplement::create(['vtc_category_id' => $this->eco->id, 'vehicle_brand_id' => $brand->id, 'amount' => 15, 'is_active' => true]);
        $quote = $this->simulate([
            'return_type' => 'same_day',
            'return_scheduled_at' => $this->at('2026-12-15 18:00'),
        ])->json('data');

        $this->postJson("/api/vtc/quotes/{$quote['id']}/select", ['category_id' => $this->eco->uuid, 'vehicle_brand_id' => $brand->id])
            ->assertOk()
            ->assertJsonPath('data.selection.price', 110.4); // (100 + 15) x 0.8 x 1.2
    }

    public function test_same_day_return_on_another_day_is_refused(): void
    {
        $this->simulate([
            'return_type' => 'same_day',
            'return_scheduled_at' => $this->at('2026-12-16 18:00'),
        ])->assertStatus(422);
    }

    // --- forfaits ---------------------------------------------------------

    public function test_matching_zones_give_the_forfait_ttc_price(): void
    {
        $this->forfait(75);

        $response = $this->simulate([], self::PARIS, self::CDG)->assertOk();

        $this->assertEquals(75.00, $this->ecoTotal($response));
        $eco = collect($response->json('data.prices'))->firstWhere('category_code', 'eco');
        $this->assertEquals('flat_rate', $eco['pricing_mode']);
        $van = collect($response->json('data.prices'))->firstWhere('category_code', 'van');
        $this->assertEquals(112.50, $van['final_total']); // multiplier on the base forfait
    }

    public function test_forfait_works_in_the_reverse_direction(): void
    {
        $this->forfait(75);

        $this->assertEquals(75.00, $this->ecoTotal($this->simulate([], self::CDG, self::PARIS)->assertOk()));
    }

    public function test_an_etape_removes_the_forfait_and_bills_by_meter(): void
    {
        $this->forfait(75);

        $response = $this->simulate([
            'stops' => [['address' => self::VERSAILLES['address'], 'latitude' => self::VERSAILLES['lat'], 'longitude' => self::VERSAILLES['lng']]],
        ], self::PARIS, self::CDG)->assertOk();

        $eco = collect($response->json('data.prices'))->firstWhere('category_code', 'eco');
        $this->assertEquals('meter', $eco['pricing_mode']);
        $this->assertEquals(120.00, $eco['final_total']); // two legs of 20 km = 40 km = 100 HT; 60 min free
    }

    public function test_pickup_outside_the_zones_is_billed_by_meter(): void
    {
        $this->forfait(75);

        $eco = collect($this->simulate([], self::VERSAILLES, self::CDG)->json('data.prices'))->firstWhere('category_code', 'eco');
        $this->assertEquals('meter', $eco['pricing_mode']);
    }

    public function test_forfait_return_costs_twice_without_the_round_trip_discount(): void
    {
        $this->forfait(75);

        $response = $this->simulate([
            'return_type' => 'same_day',
            'return_scheduled_at' => $this->at('2026-12-15 18:00'),
        ], self::PARIS, self::CDG)->assertOk();

        $this->assertEquals(150.00, $this->ecoTotal($response));
        $eco = collect($response->json('data.prices'))->firstWhere('category_code', 'eco');
        $this->assertSame([], collect($eco['discounts'])->where('source', 'round_trip_discount')->all());
    }

    // --- promo codes ------------------------------------------------------

    public function test_promo_code_applies_to_meter_prices(): void
    {
        PromoCode::create(['code' => 'VTC10', 'discount_type' => 'percentage', 'discount_value' => 10, 'target_type' => 'all', 'service_scope' => 'vtc', 'is_active' => true]);

        $this->assertEquals(54.00, $this->ecoTotal($this->simulate(['discount_code' => 'vtc10'])->assertOk())); // 50 - 10 % = 45 HT
    }

    public function test_promo_code_applies_to_forfaits(): void
    {
        $this->forfait(75);
        PromoCode::create(['code' => 'VTC10', 'discount_type' => 'percentage', 'discount_value' => 10, 'target_type' => 'all', 'service_scope' => 'vtc', 'is_active' => true]);

        $this->assertEquals(67.50, $this->ecoTotal($this->simulate(['discount_code' => 'VTC10'], self::PARIS, self::CDG)->assertOk()));
    }

    public function test_an_lcp_only_promo_code_does_not_apply_to_vtc(): void
    {
        PromoCode::create(['code' => 'LCP10', 'discount_type' => 'percentage', 'discount_value' => 10, 'target_type' => 'all', 'is_active' => true]);

        $this->assertEquals(60.00, $this->ecoTotal($this->simulate(['discount_code' => 'LCP10'])->assertOk()));
    }

    public function test_promo_code_stacks_with_the_round_trip_discount(): void
    {
        PromoCode::create(['code' => 'ALL5', 'discount_type' => 'fixed', 'discount_value' => 5, 'target_type' => 'all', 'service_scope' => 'all', 'is_active' => true]);

        $response = $this->simulate([
            'discount_code' => 'ALL5',
            'return_type' => 'same_day',
            'return_scheduled_at' => $this->at('2026-12-15 18:00'),
        ])->assertOk();

        $this->assertEquals(90.00, $this->ecoTotal($response)); // 100 - 20 % - 5 = 75 HT
    }

    // --- globe % (time / day rules) ----------------------------------------

    private function fridayEvening(float $percent = 20, string $appliesTo = 'all'): VtcPriceAdjustment
    {
        return VtcPriceAdjustment::create([
            'name' => 'Vendredi soir', 'percent' => $percent, 'days' => [5], 'start_time' => '18:00', 'end_time' => '02:00', 'applies_to' => $appliesTo,
        ]);
    }

    public function test_day_and_time_rule_changes_the_price_inside_its_window_only(): void
    {
        $this->fridayEvening(20);

        $inside = $this->simulate(['scheduled_at' => $this->at('2026-12-18 20:00')])->assertOk();
        $this->assertEquals(72.00, $this->ecoTotal($inside)); // 50 + 20 % = 60 HT

        $this->assertEquals(60.00, $this->ecoTotal($this->simulate(['scheduled_at' => $this->at('2026-12-18 17:59')])));
        $this->assertEquals(60.00, $this->ecoTotal($this->simulate(['scheduled_at' => $this->at('2026-12-16 20:00')])));
    }

    public function test_overnight_window_still_applies_after_midnight(): void
    {
        $this->fridayEvening(20);

        $this->assertEquals(72.00, $this->ecoTotal($this->simulate(['scheduled_at' => $this->at('2026-12-19 01:00')])));
        $this->assertEquals(60.00, $this->ecoTotal($this->simulate(['scheduled_at' => $this->at('2026-12-19 02:00')])));
        // The Saturday evening is not part of Friday's window.
        $this->assertEquals(60.00, $this->ecoTotal($this->simulate(['scheduled_at' => $this->at('2026-12-19 20:00')])));
    }

    public function test_negative_rule_lowers_the_price(): void
    {
        VtcPriceAdjustment::create(['name' => 'Creux', 'percent' => -10, 'days' => [2], 'start_time' => '09:00', 'end_time' => '12:00', 'applies_to' => 'all']);

        $this->assertEquals(54.00, $this->ecoTotal($this->simulate())); // Tuesday 10:00
    }

    public function test_overlapping_rules_add_up(): void
    {
        $this->fridayEvening(20);
        VtcPriceAdjustment::create(['name' => 'Fêtes', 'percent' => 10, 'days' => [5], 'start_time' => '19:00', 'end_time' => '23:00', 'applies_to' => 'all']);

        $response = $this->simulate(['scheduled_at' => $this->at('2026-12-18 20:00')])->assertOk();

        $this->assertEquals(78.00, $this->ecoTotal($response)); // 50 + 30 % = 65 HT
    }

    public function test_rule_scoped_to_forfaits_leaves_the_meter_alone_and_vice_versa(): void
    {
        $this->forfait(75);
        $this->fridayEvening(20, 'flat_rate');
        $friday = $this->at('2026-12-18 20:00');

        $this->assertEquals(90.00, $this->ecoTotal($this->simulate(['scheduled_at' => $friday], self::PARIS, self::CDG)));
        $this->assertEquals(60.00, $this->ecoTotal($this->simulate(['scheduled_at' => $friday])));
    }

    public function test_time_rule_applies_to_forfaits_before_the_promo_code(): void
    {
        $this->forfait(75);
        $this->fridayEvening(20);
        PromoCode::create(['code' => 'VTC10', 'discount_type' => 'percentage', 'discount_value' => 10, 'target_type' => 'all', 'service_scope' => 'vtc', 'is_active' => true]);

        $response = $this->simulate(['scheduled_at' => $this->at('2026-12-18 20:00'), 'discount_code' => 'VTC10'], self::PARIS, self::CDG);

        $this->assertEquals(81.00, $this->ecoTotal($response)); // 75 +20 % = 90, -10 % = 81
    }
}
