<?php

namespace Tests\Feature;

use App\Mail\RideAvailableMail;
use App\Models\DriverProfile;
use App\Models\Ride;
use App\Models\TripType;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleBrand;
use App\Models\VehicleClass;
use App\Models\VehicleModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Tests\TestCase;

class RideWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $customer;
    private User $driverUser1;
    private DriverProfile $driverProfile1;
    private User $driverUser2;
    private DriverProfile $driverProfile2;
    private TripType $tripType;
    private Vehicle $vehicle;

    protected function setUp(): void
    {
        parent::setUp();

        $adminType = \App\Models\UserType::firstOrCreate(
            ['name' => 'admin'],
            ['display_name' => 'Admin', 'is_admin' => true, 'is_driver' => false]
        );
        $clientType = \App\Models\UserType::firstOrCreate(
            ['name' => 'client'],
            ['display_name' => 'Client', 'is_admin' => false, 'is_driver' => false]
        );
        $driverType = \App\Models\UserType::firstOrCreate(
            ['name' => 'driver'],
            ['display_name' => 'Driver', 'is_admin' => false, 'is_driver' => true]
        );

        // Create Admin
        $this->admin = User::factory()->create([
            'user_type_id' => $adminType->id,
            'is_active' => true,
        ]);

        // Create Customer
        $this->customer = User::factory()->create([
            'user_type_id' => $clientType->id,
            'is_active' => true,
        ]);

        $licenseType = \App\Models\LicenseType::firstOrCreate(
            ['code' => 'B'],
            ['name' => 'Permis B', 'is_active' => true]
        );

        // Create Driver 1
        $this->driverUser1 = User::factory()->create([
            'user_type_id' => $driverType->id,
            'is_active' => true,
        ]);
        $this->driverProfile1 = DriverProfile::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $this->driverUser1->id,
            'license_type_id' => $licenseType->id,
            'is_verified' => true,
            'license_number' => 'LIC-12345',
            'status' => 'approved',
        ]);

        // Create Driver 2
        $this->driverUser2 = User::factory()->create([
            'user_type_id' => $driverType->id,
            'is_active' => true,
        ]);
        $this->driverProfile2 = DriverProfile::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $this->driverUser2->id,
            'license_type_id' => $licenseType->id,
            'is_verified' => true,
            'license_number' => 'LIC-67890',
            'status' => 'approved',
        ]);

        // Trip Type
        $this->tripType = TripType::firstOrCreate(
            ['name' => 'transfer'],
            ['display_name' => 'Transfert Simple', 'is_active' => true]
        );

        // Vehicle Brand / Model / Vehicle
        $brand = VehicleBrand::firstOrCreate(
            ['slug' => 'mercedes-benz'],
            ['name' => 'Mercedes-Benz', 'is_active' => true]
        );
        $model = VehicleModel::firstOrCreate(
            ['slug' => 'classe-s'],
            [
                'vehicle_brand_id' => $brand->id,
                'name' => 'Classe S',
                'vehicle_class' => 'luxury',
                'is_active' => true,
            ]
        );
        $this->vehicle = Vehicle::create([
            'uuid' => (string) Str::uuid(),
            'vehicle_model_id' => $model->id,
            'license_plate' => 'AA-123-BB',
            'color' => 'Noir Obsidienne',
            'year' => 2024,
            'passenger_capacity' => 4,
            'luggage_capacity' => 3,
            'is_active' => true,
        ]);
    }

    private function createConfirmedRide(): Ride
    {
        return Ride::create([
            'uuid' => (string) Str::uuid(),
            'booking_reference' => 'LCP-' . strtoupper(Str::random(6)),
            'customer_id' => $this->customer->id,
            'trip_type_id' => $this->tripType->id,
            'pickup_address' => 'Gare de Lyon, Paris',
            'pickup_latitude' => 48.8448,
            'pickup_longitude' => 2.3735,
            'dropoff_address' => 'Aéroport CDG, Roissy',
            'dropoff_latitude' => 49.0097,
            'dropoff_longitude' => 2.5479,
            'scheduled_at' => now()->addDays(2),
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_type' => 'full',
            'payment_channel' => 'card',
            'base_price' => 120.00,
            'total_price' => 120.00,
            'final_price' => 120.00,
            'driver_earnings' => 80.00,
            'amount_paid' => 120.00,
            'passenger_count' => 2,
            'has_luggage' => true,
            'requires_child_seat' => false,
            'is_round_trip' => false,
            'estimated_distance_km' => 30.5,
            'estimated_duration_min' => 45,
            'is_hidden_from_users' => false,
        ]);
    }

    public function test_driver_can_see_available_pool_rides_with_masked_sensitive_info(): void
    {
        $ride = $this->createConfirmedRide();

        $response = $this->actingAs($this->driverUser1, 'api')
            ->getJson('/api/rides?as=driver&scope=available');

        $response->assertStatus(200);
        $data = $response->json('data');
        $this->assertNotEmpty($data);

        $rideItem = collect($data)->firstWhere('id', $ride->uuid);
        $this->assertNotNull($rideItem);
        $this->assertTrue($rideItem['can_claim']);

        // Sensitive details are masked
        $this->assertNull($rideItem['customer']);
        $this->assertNull($rideItem['vehicle']);
        $this->assertEquals(0, $rideItem['pricing']['final_price']);

        // Public trip details are visible
        $this->assertEquals('Gare de Lyon, Paris', $rideItem['trip']['pickup']['address']);
        $this->assertEquals('Aéroport CDG, Roissy', $rideItem['trip']['dropoff']['address']);
    }

    public function test_driver_can_claim_available_ride_and_unlocks_details(): void
    {
        $ride = $this->createConfirmedRide();

        $response = $this->actingAs($this->driverUser1, 'api')
            ->postJson("/api/rides/{$ride->uuid}/claim");

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
            ]);

        $ride->refresh();
        $this->assertEquals('assigned', $ride->status);
        $this->assertEquals($this->driverProfile1->id, $ride->driver_id);

        // Status history recorded
        $this->assertDatabaseHas('ride_status_history', [
            'ride_id' => $ride->id,
            'to_status' => 'assigned',
            'changed_by' => $this->driverUser1->id,
        ]);

        // Viewing assigned ride unlocks customer info
        $viewResponse = $this->actingAs($this->driverUser1, 'api')
            ->getJson("/api/rides/{$ride->uuid}");

        $viewResponse->assertStatus(200);
        $viewData = $viewResponse->json('data');
        $this->assertNotNull($viewData['customer']);
        $this->assertEquals($this->customer->full_name, $viewData['customer']['name']);
        $this->assertEquals(80.00, $viewData['pricing']['driver_earnings']);
    }

    public function test_cannot_claim_already_claimed_ride_concurrency(): void
    {
        $ride = $this->createConfirmedRide();

        // Driver 1 claims ride
        $this->actingAs($this->driverUser1, 'api')
            ->postJson("/api/rides/{$ride->uuid}/claim")
            ->assertStatus(200);

        // Driver 2 tries to claim same ride
        $response = $this->actingAs($this->driverUser2, 'api')
            ->postJson("/api/rides/{$ride->uuid}/claim");

        $response->assertStatus(409);
    }

    public function test_driver_can_decline_future_ride_with_reason(): void
    {
        Mail::fake();

        $ride = $this->createConfirmedRide();

        // Driver 1 claims ride
        $this->actingAs($this->driverUser1, 'api')
            ->postJson("/api/rides/{$ride->uuid}/claim")
            ->assertStatus(200);

        // Driver 1 declines ride with reason
        $response = $this->actingAs($this->driverUser1, 'api')
            ->postJson("/api/rides/{$ride->uuid}/decline", [
                'reason' => 'Problème mécanique imprévu',
            ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
            ]);

        $ride->refresh();
        $this->assertEquals('confirmed', $ride->status);
        $this->assertNull($ride->driver_id);

        // History recorded with reason
        $this->assertDatabaseHas('ride_status_history', [
            'ride_id' => $ride->id,
            'to_status' => 'confirmed',
            'changed_by' => $this->driverUser1->id,
        ]);
        $history = \App\Models\RideStatusHistory::where('ride_id', $ride->id)
            ->where('to_status', 'confirmed')
            ->latest('id')
            ->first();
        $this->assertNotNull($history);
        $this->assertStringContainsString('Problème mécanique imprévu', $history->reason);

        // Other driver (driver 2) was notified via email
        Mail::assertQueued(RideAvailableMail::class, function ($mail) {
            return $mail->hasTo($this->driverUser2->email);
        });
    }

    public function test_admin_can_hold_and_activate_ride(): void
    {
        Mail::fake();

        $ride = $this->createConfirmedRide();

        // Admin puts on hold
        $this->actingAs($this->admin, 'api')
            ->postJson("/api/rides/{$ride->uuid}/hold")
            ->assertStatus(200);

        $ride->refresh();
        $this->assertEquals('pending', $ride->status);

        // Driver sees pending ride but cannot claim
        $checkPool = $this->actingAs($this->driverUser1, 'api')
            ->getJson("/api/rides?as=driver&scope=available");
        $poolData = $checkPool->json('data');
        $item = collect($poolData)->firstWhere('id', $ride->uuid);
        $this->assertNotNull($item);
        $this->assertFalse($item['can_claim']);

        $claimAttempt = $this->actingAs($this->driverUser1, 'api')
            ->postJson("/api/rides/{$ride->uuid}/claim");
        $claimAttempt->assertStatus(409);

        // Admin activates ride
        $this->actingAs($this->admin, 'api')
            ->postJson("/api/rides/{$ride->uuid}/activate")
            ->assertStatus(200);

        $ride->refresh();
        $this->assertEquals('confirmed', $ride->status);

        // Active drivers notified
        Mail::assertQueued(RideAvailableMail::class);
    }

    public function test_admin_can_hide_and_unhide_ride_online(): void
    {
        $ride = $this->createConfirmedRide();

        // Admin hides ride
        $this->actingAs($this->admin, 'api')
            ->postJson("/api/rides/{$ride->uuid}/hide")
            ->assertStatus(200);

        $ride->refresh();
        $this->assertTrue((bool) $ride->is_hidden_from_users);

        // Driver cannot see hidden ride in pool
        $driverPool = $this->actingAs($this->driverUser1, 'api')
            ->getJson("/api/rides?as=driver&scope=available");
        $this->assertEmpty($driverPool->json('data'));

        // Customer cannot see hidden ride
        $customerRides = $this->actingAs($this->customer, 'api')
            ->getJson("/api/rides?as=client");
        $this->assertEmpty($customerRides->json('data'));

        // Admin can see it
        $adminRides = $this->actingAs($this->admin, 'api')
            ->getJson("/api/rides");
        $this->assertNotEmpty($adminRides->json('data'));

        // Admin unhides ride
        $this->actingAs($this->admin, 'api')
            ->postJson("/api/rides/{$ride->uuid}/unhide")
            ->assertStatus(200);

        $ride->refresh();
        $this->assertFalse((bool) $ride->is_hidden_from_users);
    }
}
