<?php

namespace Tests\Feature;

use App\Models\Prix;
use App\Models\PromoCode;
use App\Models\RetourChauffeur;
use App\Models\TripType;
use App\Services\LocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Touch point: promo_codes.service_scope. The public LCP quote endpoint must
 * honour LCP/legacy codes and ignore VTC-only ones.
 */
class LcpQuotePromoScopeHttpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Prix::create(['montant' => 2.00, 'is_active' => true]);
        RetourChauffeur::create(['montant' => 0, 'is_active' => true]);

        $this->mock(LocationService::class, function (MockInterface $mock) {
            $mock->shouldReceive('routeDistance')->andReturn(['distance_km' => 50.0, 'duration_minutes' => 60, 'source' => 'osrm']);
        });
    }

    private function quote(?string $code): array
    {
        $trip = TripType::query()->first() ?? TripType::create(['name' => 'Trajet', 'display_name' => 'Trajet', 'slug' => 'trajet', 'is_active' => true]);

        return $this->postJson('/api/rides/quote', array_filter([
            'trip_type_id' => $trip->id,
            'pickup_address' => 'Paris', 'pickup_latitude' => 48.85, 'pickup_longitude' => 2.35,
            'dropoff_address' => 'Lille', 'dropoff_latitude' => 50.63, 'dropoff_longitude' => 3.06,
            'vehicle_brand_name' => 'Autre', 'vehicle_model_name' => 'Autre',
            'discount_code' => $code,
        ]))->assertOk()->json('data');
    }

    private function code(string $code, ?string $scope): void
    {
        PromoCode::create(['code' => $code, 'discount_type' => 'percentage', 'discount_value' => 10, 'target_type' => 'all', 'service_scope' => $scope, 'is_active' => true]);
    }

    public function test_lcp_quote_applies_lcp_and_all_scoped_codes_but_ignores_vtc_only_ones(): void
    {
        $this->code('LCP10', 'lcp');
        $this->code('ALL10', 'all');
        $this->code('VTC10', 'vtc');

        $full = $this->quote(null);
        $this->assertEquals(0, $full['discount_amount'] ?? 0);

        $this->assertGreaterThan(0, $this->quote('LCP10')['discount_amount']);
        $this->assertGreaterThan(0, $this->quote('ALL10')['discount_amount']);
        $this->assertEquals(0, $this->quote('VTC10')['discount_amount'] ?? 0);
    }

    public function test_lcp_client_books_from_a_quote_at_the_quoted_price_and_the_ride_stays_lcp(): void
    {
        $clientType = \App\Models\UserType::firstOrCreate(['name' => 'client'], ['display_name' => 'Client', 'is_admin' => false, 'is_driver' => false]);
        $client = \App\Models\User::factory()->create(['user_type_id' => $clientType->id, 'is_active' => true]);
        $this->code('LCP10', 'lcp');

        $quote = $this->quote('LCP10');
        $trip = TripType::first();

        $response = $this->actingAs($client, 'api')->postJson('/api/rides', [
            'quote_id' => $quote['id'],
            'trip_type_id' => $trip->id,
            'pickup_address' => 'Paris', 'pickup_latitude' => 48.85, 'pickup_longitude' => 2.35,
            'dropoff_address' => 'Lille', 'dropoff_latitude' => 50.63, 'dropoff_longitude' => 3.06,
            'passenger_count' => 2,
            'scheduled_at' => now()->addDays(3)->toDateTimeString(),
            'discount_code' => 'LCP10',
        ]);

        $response->assertOk()->assertJsonPath('success', true);
        $ride = \App\Models\Ride::firstOrFail();
        // 50 km x 2.00 = 100, -10% promo = 90, +20% VAT = 108.
        $this->assertEquals(108.0, (float) $ride->final_price);
        $this->assertSame($client->id, $ride->customer_id);
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('rides', 'service_line') && $ride->service_line === 'vtc');
    }
}
