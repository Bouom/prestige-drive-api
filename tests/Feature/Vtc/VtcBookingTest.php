<?php

namespace Tests\Feature\Vtc;

use App\Models\Prix;
use App\Models\User;
use App\Models\UserType;
use App\Models\VtcCategory;
use App\Models\VtcPricingRule;
use App\Models\VtcQuote;
use App\Models\VtcRide;
use App\Services\LocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Mockery\MockInterface;
use Tests\TestCase;

class VtcBookingTest extends TestCase
{
    use RefreshDatabase;

    private User $client;

    private User $admin;

    private VtcCategory $eco;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        config(['lcp.vtc.enabled' => true, 'lcp.vtc.require_card_on_file' => false]);
        Prix::create(['montant' => 2.50, 'is_active' => true]);

        $this->eco = VtcCategory::create(['code' => 'eco', 'name' => 'Eco', 'max_passengers' => 4, 'max_luggage' => 3]);
        VtcPricingRule::create(['vtc_category_id' => $this->eco->id, 'multiplier' => 1.00]);

        $clientType = UserType::firstOrCreate(['name' => 'client'], ['display_name' => 'Client', 'is_admin' => false]);
        $adminType = UserType::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'is_admin' => true]);

        $this->client = User::factory()->create([
            'user_type_id' => $clientType->id,
            'address' => '10 rue de Paris',
            'postal_code' => '75001',
            'city' => 'Paris',
            'country' => 'France',
        ]);
        $this->admin = User::factory()->create(['user_type_id' => $adminType->id]);

        $this->mock(LocationService::class, function (MockInterface $mock) {
            $mock->shouldReceive('routeDistance')->andReturn(['distance_km' => 20.0, 'duration_minutes' => 30, 'source' => 'osrm']);
        });
    }

    /** A guest simulation in two days with Eco selected (60 € TTC). */
    private function selectedQuote(): VtcQuote
    {
        $quote = $this->postJson('/api/vtc/quotes', [
            'pickup_address' => 'A', 'pickup_latitude' => 48.89, 'pickup_longitude' => 2.33,
            'dropoff_address' => 'B', 'dropoff_latitude' => 48.83, 'dropoff_longitude' => 2.35,
            'scheduled_at' => now()->addDays(2)->toIso8601String(),
            'passenger_count' => 1,
            'email' => 'guest@example.com',
            'phone' => '+33 6 00 00 00 00',
        ])->assertOk()->json('data');

        $this->postJson("/api/vtc/quotes/{$quote['id']}/select", ['category_id' => $this->eco->uuid])->assertOk();

        return VtcQuote::where('uuid', $quote['id'])->firstOrFail();
    }

    private function book(VtcQuote $quote, string $channel, array $extra = [])
    {
        return $this->actingAs($this->client, 'api')->postJson('/api/vtc/rides', array_merge([
            'quote_id' => $quote->uuid,
            'payment_channel' => $channel,
            'accept_terms' => true,
        ], $extra));
    }

    public function test_cash_booking_is_firm_immediately(): void
    {
        $quote = $this->selectedQuote();

        $this->book($quote, 'cash')
            ->assertOk()
            ->assertJsonPath('data.status', 'awaiting_driver')
            ->assertJsonPath('data.price.final_price', 60);

        $ride = VtcRide::firstOrFail();
        $this->assertStringStartsWith('VTC-', $ride->booking_reference);
        $this->assertEquals($ride->id, $quote->fresh()->converted_to_vtc_ride_id);
        $this->assertEquals($this->client->id, $quote->fresh()->user_id);
        $this->assertNotNull($ride->confirmed_at);
    }

    public function test_card_booking_waits_for_payment(): void
    {
        $this->book($this->selectedQuote(), 'card')->assertOk()->assertJsonPath('data.status', 'pending_payment');
    }

    public function test_a_simulation_cannot_be_booked_twice(): void
    {
        $quote = $this->selectedQuote();
        $this->book($quote, 'cash')->assertOk();
        $this->book($quote, 'cash')->assertStatus(422);
    }

    public function test_terms_must_be_accepted(): void
    {
        $this->book($this->selectedQuote(), 'cash', ['accept_terms' => false])->assertStatus(422);
    }

    public function test_address_is_required_when_the_account_has_none(): void
    {
        $this->client->update(['address' => null]);

        $this->book($this->selectedQuote(), 'cash')->assertStatus(422)->assertJsonPath('data.code', 'address_required');

        $this->book($this->selectedQuote(), 'cash', ['address' => '5 avenue Foch'])->assertOk();
        $this->assertEquals('5 avenue Foch', $this->client->fresh()->address);
    }

    public function test_personal_discount_updates_a_guest_price_before_booking(): void
    {
        $this->client->update(['discount_percentage' => 10]);
        $quote = $this->selectedQuote();

        $this->book($quote, 'cash')->assertStatus(409)->assertJsonPath('data.new_price', 54);

        // Second attempt books at the updated price.
        $this->book($quote, 'cash')->assertOk()->assertJsonPath('data.price.final_price', 54);
    }

    public function test_confirmed_booking_cancellation_goes_through_admin(): void
    {
        $this->book($this->selectedQuote(), 'cash')->assertOk();
        $ride = VtcRide::firstOrFail();

        $this->actingAs($this->client, 'api')->postJson("/api/vtc/rides/{$ride->uuid}/cancel")->assertStatus(422);

        $this->actingAs($this->client, 'api')
            ->postJson("/api/vtc/rides/{$ride->uuid}/request-cancellation", ['reason' => 'Changement de programme'])
            ->assertOk();
        $this->assertEquals('awaiting_driver', $ride->fresh()->status);

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/vtc/rides/{$ride->uuid}/cancel", ['reason' => 'Demande client'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled_by_client');
    }

    public function test_unpaid_card_booking_can_be_dropped_by_the_client(): void
    {
        $this->book($this->selectedQuote(), 'card')->assertOk();
        $ride = VtcRide::firstOrFail();

        $this->actingAs($this->client, 'api')
            ->postJson("/api/vtc/rides/{$ride->uuid}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled_by_client');
    }

    public function test_other_clients_cannot_see_a_booking(): void
    {
        $this->book($this->selectedQuote(), 'cash')->assertOk();
        $ride = VtcRide::firstOrFail();
        $stranger = User::factory()->create(['user_type_id' => $this->client->user_type_id]);

        $this->actingAs($stranger, 'api')->getJson("/api/vtc/rides/{$ride->uuid}")->assertNotFound();
    }

    public function test_scheduler_releases_unpaid_bookings_and_alerts_on_rides_without_driver(): void
    {
        $this->book($this->selectedQuote(), 'card')->assertOk();
        $unpaid = VtcRide::firstOrFail();
        $unpaid->forceFill(['created_at' => now()->subHours(2)])->save();

        $this->book($this->selectedQuote(), 'cash')->assertOk();
        $noDriver = VtcRide::where('id', '!=', $unpaid->id)->firstOrFail();
        $noDriver->update(['scheduled_at' => now()->addHours(6)]);

        $this->artisan('vtc:process-rides')->assertSuccessful();

        $this->assertEquals('cancelled_by_admin', $unpaid->fresh()->status);
        $this->assertNotNull($noDriver->fresh()->no_driver_alert_sent_at);
    }
}
