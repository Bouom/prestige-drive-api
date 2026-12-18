<?php

namespace Tests\Feature;

use App\Http\Resources\DocumentResource;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Prix;
use App\Models\RetourChauffeur;
use App\Models\TripType;
use App\Models\User;
use App\Models\UserType;
use App\Services\LocationService;
use App\Support\LoginPortals;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Regression tests for the "known bugs" list of docs/GO-LIVE.md (section 7).
 */
class KnownBugsHttpTest extends TestCase
{
    use RefreshDatabase;

    private function client(): User
    {
        $type = UserType::firstOrCreate(['name' => 'client'], ['display_name' => 'Client', 'is_admin' => false, 'is_driver' => false]);

        return User::factory()->create(['user_type_id' => $type->id, 'is_active' => true]);
    }

    public function test_booking_without_a_date_is_refused_with_422_not_a_database_error(): void
    {
        Prix::create(['montant' => 2.00, 'is_active' => true]);
        RetourChauffeur::create(['montant' => 0, 'is_active' => true]);
        $this->mock(LocationService::class, function (MockInterface $mock) {
            $mock->shouldReceive('routeDistance')->andReturn(['distance_km' => 50.0, 'duration_minutes' => 60, 'source' => 'osrm']);
        });
        $trip = TripType::create(['name' => 'Trajet', 'display_name' => 'Trajet', 'slug' => 'trajet', 'is_active' => true]);

        $response = $this->actingAs($this->client(), 'api')->postJson('/api/rides', [
            'trip_type_id' => $trip->id,
            'pickup_address' => 'Paris', 'pickup_latitude' => 48.85, 'pickup_longitude' => 2.35,
            'dropoff_address' => 'Lille', 'dropoff_latitude' => 50.63, 'dropoff_longitude' => 3.06,
            'passenger_count' => 2,
        ]);

        $response->assertStatus(422)->assertJsonPath('success', false)->assertJsonStructure(['data' => ['scheduled_at']]);
        $this->assertDatabaseCount('rides', 0);
    }

    private function document(array $attrs): Document
    {
        $owner = $this->client();
        $type = DocumentType::firstOrCreate(['name' => 'kbis_test'], ['display_name' => 'Kbis', 'applies_to' => ['company'], 'is_required' => true, 'is_active' => true]);

        return Document::create(array_merge([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'documentable_type' => User::class,
            'documentable_id' => $owner->id,
            'document_type_id' => $type->id,
            'file_name' => 'doc.pdf',
            'file_path' => 'documents/doc.pdf',
            'status' => 'pending',
        ], $attrs));
    }

    public function test_document_resource_reports_dates_and_status_from_the_real_columns(): void
    {
        $doc = $this->document([
            'issued_at' => now()->subYear()->toDateString(),
            'expires_at' => now()->addDays(10)->toDateString(),
            'status' => 'approved',
            'verified_by' => $this->client()->id,
            'verified_at' => now(),
        ])->load('verifiedBy');

        $data = (new DocumentResource($doc))->toArray(request());

        $this->assertSame(now()->subYear()->toDateString(), $data['issued_at']);
        $this->assertSame(now()->addDays(10)->toDateString(), $data['expires_at']);
        $this->assertSame($data['expires_at'], $data['expiry_date'], 'old key kept for the existing screens');
        $this->assertSame('approved', $data['status']);
        $this->assertTrue($data['is_verified']);
        $this->assertFalse($data['is_expired']);
        $this->assertTrue($data['expires_soon']);
        $this->assertNotNull($data['verifier']->resource, 'verifier is loaded through verifiedBy');
    }

    public function test_document_resource_expiry_flags_are_right_far_from_and_past_the_date(): void
    {
        $far = (new DocumentResource($this->document(['expires_at' => now()->addDays(200)->toDateString()])))->toArray(request());
        $this->assertFalse($far['expires_soon'], 'a document expiring in 200 days is not "soon"');
        $this->assertFalse($far['is_expired']);

        $past = (new DocumentResource($this->document(['expires_at' => now()->subDays(3)->toDateString(), 'status' => 'pending'])))->toArray(request());
        $this->assertTrue($past['is_expired']);
        $this->assertFalse($past['expires_soon']);
        $this->assertFalse($past['is_verified']);

        $none = (new DocumentResource($this->document([])))->toArray(request());
        $this->assertNull($none['expires_at']);
        $this->assertFalse($none['is_expired']);
    }

    private function accountOfType(string $name, bool $admin = false, bool $driver = false): User
    {
        $type = UserType::firstOrCreate(['name' => $name], ['display_name' => ucfirst($name), 'is_admin' => $admin, 'is_driver' => $driver]);

        return User::factory()->create(['user_type_id' => $type->id, 'is_active' => true]);
    }

    public function test_a_social_sign_in_can_never_enter_the_admin_portal_and_follows_strict_portals(): void
    {
        $admin = $this->accountOfType('admin', admin: true);
        $client = $this->accountOfType('client');

        // The admin portal is password-only.
        $this->assertTrue(LoginPortals::allows($admin, 'admin'));
        $this->assertFalse(LoginPortals::allows($admin, 'admin', viaSocial: true));
        $this->assertFalse(LoginPortals::allows($client, 'admin', viaSocial: true));

        // No portal asked: legacy behaviour until LCP_STRICT_PORTALS is on…
        config(['lcp.strict_portals' => false]);
        $this->assertTrue(LoginPortals::allows($admin, null, viaSocial: true));

        // …then a missing portal means "client", which refuses staff.
        config(['lcp.strict_portals' => true]);
        $this->assertFalse(LoginPortals::allows($admin, null, viaSocial: true));
        $this->assertTrue(LoginPortals::allows($client, null, viaSocial: true));
        $this->assertTrue(LoginPortals::allows($client, 'client', viaSocial: true));
    }

    public function test_password_login_still_uses_the_same_portal_rule(): void
    {
        config(['lcp.strict_portals' => true]);
        $admin = $this->accountOfType('admin', admin: true);
        $admin->update(['password' => bcrypt('Secret-pass-123')]);

        $this->postJson('/api/auth/login', ['email' => $admin->email, 'password' => 'Secret-pass-123', 'portal' => 'client'])
            ->assertStatus(401)->assertJsonPath('message', 'Identifiants non valides.');
        $this->postJson('/api/auth/login', ['email' => $admin->email, 'password' => 'Secret-pass-123'])
            ->assertStatus(401);
    }
}
