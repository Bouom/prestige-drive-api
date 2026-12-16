<?php

namespace Tests\Feature;

use App\Mail\ComplianceNoticeMail;
use App\Models\Company;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\DriverProfile;
use App\Models\LicenseType;
use App\Models\Ride;
use App\Models\TripType;
use App\Models\User;
use App\Models\UserType;
use App\Models\VtcCategory;
use Carbon\Carbon;
use Database\Seeders\VtcDocumentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Ticket 05: document enforcement across LCP and VTC, driven through HTTP.
 * `documents:check-expiry` is only the trigger; the clock is controlled.
 */
class DocumentEnforcementHttpTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $client;

    /** Valid documents, will be the one whose card expires. */
    private User $expiring;

    /** Valid documents throughout. */
    private User $healthy;

    /** Legacy LCP driver: verified long ago, no document on file at all. */
    private User $legacy;

    private TripType $tripType;

    private UserType $driverType;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Mail::fake();
        $this->travelTo(Carbon::parse('2027-03-01 09:00:00'));
        config(['lcp.documents.enforcement' => 'report', 'lcp.documents.enforce_from' => null, 'lcp.documents.expiry_warning_days' => 60]);

        foreach (['driving_license', 'vtc_card', 'id_card'] as $name) {
            DocumentType::updateOrCreate(['name' => $name], [
                'display_name' => $name, 'applies_to' => ['driver'], 'is_required' => true,
                'requires_expiry_date' => true, 'is_active' => true,
            ]);
        }
        DocumentType::updateOrCreate(['name' => 'company_insurance'], [
            'display_name' => 'Assurance société', 'applies_to' => ['company'], 'is_required' => true,
            'requires_expiry_date' => true, 'is_active' => true,
        ]);

        $this->driverType = UserType::firstOrCreate(['name' => 'driver'], ['display_name' => 'Chauffeur', 'is_admin' => false, 'is_driver' => true]);
        $adminType = UserType::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'is_admin' => true]);
        $clientType = UserType::firstOrCreate(['name' => 'client'], ['display_name' => 'Client', 'is_admin' => false]);
        UserType::firstOrCreate(['name' => 'company'], ['display_name' => 'Société', 'is_admin' => false]);
        $this->tripType = TripType::firstOrCreate(['name' => 'transfer'], ['display_name' => 'Transfert', 'is_active' => true]);

        $this->admin = User::factory()->create(['user_type_id' => $adminType->id]);
        $this->client = User::factory()->create(['user_type_id' => $clientType->id]);

        $this->expiring = $this->lcpDriver('LIC-EXP');
        $this->healthy = $this->lcpDriver('LIC-OK');
        $this->legacy = $this->lcpDriver('LIC-OLD');

        foreach ([$this->expiring, $this->healthy] as $user) {
            foreach (['driving_license', 'vtc_card', 'id_card'] as $type) {
                $this->sendDocument($user, $type, now()->addYear())->assertOk();
            }
        }
    }

    // ------------------------------------------------------------- Helpers

    private function lcpDriver(string $licence, ?Company $company = null, bool $verified = true): User
    {
        $user = User::factory()->create(['user_type_id' => $this->driverType->id]);
        DriverProfile::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $user->id,
            'license_type_id' => LicenseType::firstOrCreate(['code' => 'B'], ['name' => 'Permis B', 'is_active' => true])->id,
            'license_number' => $licence,
            'employment_type' => $company ? 'company_employed' : 'independent',
            'company_id' => $company?->id,
            'is_verified' => $verified,
            'iban' => 'FR7630006000011234567890189',
            'status' => $verified ? 'approved' : 'pending',
        ]);

        return $user->fresh();
    }

    private function sendDocument(User $driver, string $type, ?Carbon $expiresAt)
    {
        return $this->actingAs($driver, 'api')->post("/api/drivers/{$driver->uuid}/documents", array_filter([
            'document_type_id' => DocumentType::where('name', $type)->value('id'),
            'document' => UploadedFile::fake()->create("{$type}.pdf", 100, 'application/pdf'),
            'expires_at' => $expiresAt?->toDateString(),
        ]), ['Accept' => 'application/json']);
    }

    private function sendCompanyDocument(User $user, Company $company, ?Carbon $expiresAt)
    {
        return $this->actingAs($user, 'api')->post("/api/companies/{$company->uuid}/documents", array_filter([
            'document_type_id' => DocumentType::where('name', 'company_insurance')->value('id'),
            'document' => UploadedFile::fake()->create('insurance.pdf', 100, 'application/pdf'),
            'expires_at' => $expiresAt?->toDateString(),
        ]), ['Accept' => 'application/json']);
    }

    private function checkExpiry(): void
    {
        $this->artisan('documents:check-expiry')->assertSuccessful();
    }

    private function enforce(): void
    {
        config(['lcp.documents.enforcement' => 'enforce']);
    }

    private function ride(): Ride
    {
        return Ride::create([
            'uuid' => (string) Str::uuid(),
            'booking_reference' => 'LCP-'.strtoupper(Str::random(6)),
            'customer_id' => $this->client->id,
            'trip_type_id' => $this->tripType->id,
            'pickup_address' => 'Gare de Lyon, Paris', 'pickup_latitude' => 48.8448, 'pickup_longitude' => 2.3735,
            'dropoff_address' => 'Aéroport CDG, Roissy', 'dropoff_latitude' => 49.0097, 'dropoff_longitude' => 2.5479,
            'scheduled_at' => now()->addDays(2),
            'status' => 'confirmed', 'payment_status' => 'paid', 'payment_type' => 'full', 'payment_channel' => 'card',
            'base_price' => 120, 'total_price' => 120, 'final_price' => 120, 'driver_earnings' => 80, 'amount_paid' => 120,
            'passenger_count' => 2, 'has_luggage' => false, 'requires_child_seat' => false, 'is_round_trip' => false,
            'estimated_distance_km' => 30.5, 'estimated_duration_min' => 45, 'is_hidden_from_users' => false,
        ]);
    }

    private function claim(User $driver, Ride $ride)
    {
        return $this->actingAs($driver->fresh(), 'api')->postJson("/api/rides/{$ride->uuid}/claim");
    }

    private function assign(User $driver, Ride $ride)
    {
        return $this->actingAs($this->admin, 'api')->postJson("/api/rides/{$ride->uuid}/assign", ['driver_uuid' => $driver->uuid]);
    }

    /** @return string[] driver uuids offered to the admin for this ride */
    private function eligible(Ride $ride): array
    {
        return collect($this->actingAs($this->admin, 'api')->getJson("/api/rides/{$ride->uuid}/eligible-drivers")->assertOk()->json('data'))
            ->pluck('driver_uuid')->all();
    }

    private function blockedAt(User $driver): ?string
    {
        return $this->actingAs($driver, 'api')->getJson("/api/drivers/{$driver->uuid}")->assertOk()->json('data.blocked_at');
    }

    private function titles(User $user): array
    {
        return collect($this->actingAs($user, 'api')->getJson('/api/notifications')->assertOk()->json('data'))->pluck('title')->all();
    }

    /** The driver's card runs out in $days days. */
    private function cardExpiresIn(int $days): void
    {
        $this->sendDocument($this->expiring, 'vtc_card', now()->addDays($days))->assertOk();
    }

    // -------------------------------------------------------------- Warning

    public function test_owner_is_warned_once_when_a_document_is_within_60_days_of_expiry(): void
    {
        $this->cardExpiresIn(61);
        $this->checkExpiry();
        $this->assertNotContains('Document bientôt expiré', $this->titles($this->expiring));

        $this->travel(1)->days();
        $this->checkExpiry();
        $this->assertContains('Document bientôt expiré', $this->titles($this->expiring));
        Mail::assertQueued(ComplianceNoticeMail::class, fn ($m) => $m->hasTo($this->expiring->email));

        $this->checkExpiry();
        $this->assertCount(1, array_keys($this->titles($this->expiring), 'Document bientôt expiré'));
        // The healthy driver (everything valid for a year) heard nothing.
        $this->assertNotContains('Document bientôt expiré', $this->titles($this->healthy));
    }

    public function test_an_expired_document_is_marked_expired(): void
    {
        $this->cardExpiresIn(3);
        $this->travel(4)->days();
        $this->checkExpiry();

        $card = Document::where('documentable_id', $this->expiring->driverProfile->id)
            ->whereHas('documentType', fn ($q) => $q->where('name', 'vtc_card'))->latest('id')->first();
        $this->assertEquals('expired', $card->status);
    }

    // ---------------------------------------------------------- Report mode

    public function test_report_mode_blocks_nobody_but_lists_the_account_for_the_admin(): void
    {
        $this->cardExpiresIn(2);
        $this->travel(3)->days();
        $this->checkExpiry();

        $this->assertNull($this->blockedAt($this->expiring));
        $this->claim($this->expiring, $this->ride())->assertOk();

        $report = $this->actingAs($this->admin, 'api')->getJson('/api/admin/compliance')->assertOk();
        $report->assertJsonPath('data.mode', 'report');
        $row = collect($report->json('data.rows'))->firstWhere('name', 'Chauffeur '.$this->expiring->full_name);
        $this->assertNotNull($row);
        $this->assertFalse($row['blocked']);
        $this->assertNotEmpty($row['expired']);
    }

    public function test_the_grace_period_ends_by_itself_on_the_enforce_date(): void
    {
        config(['lcp.documents.enforce_from' => now()->addDays(30)->toDateString()]);
        $this->cardExpiresIn(2);
        $this->travel(3)->days();
        $this->checkExpiry();
        $this->assertNull($this->blockedAt($this->expiring));
        $this->actingAs($this->admin, 'api')->getJson('/api/admin/compliance')->assertJsonPath('data.mode', 'report');

        $this->travel(27)->days();   // day 30: the enforce date itself
        $this->actingAs($this->admin, 'api')->getJson('/api/admin/compliance')->assertJsonPath('data.mode', 'enforce');
        $this->checkExpiry();

        $this->assertNotNull($this->blockedAt($this->expiring));
        $this->assertNull($this->blockedAt($this->healthy));
    }

    // --------------------------------------------------------- Enforce mode

    public function test_enforce_mode_blocks_an_expired_driver_out_of_claim_assign_and_matching(): void
    {
        $this->enforce();
        $this->cardExpiresIn(2);
        $this->checkExpiry();
        $this->assertNull($this->blockedAt($this->expiring), 'still valid today');

        $this->travel(3)->days();
        $ride = $this->ride();
        $this->checkExpiry();

        $this->assertNotNull($this->blockedAt($this->expiring));
        $this->claim($this->expiring, $ride)->assertStatus(403)->assertJsonPath('success', false);
        $this->assign($this->expiring, $ride)->assertStatus(422);
        $this->assertNotContains($this->expiring->uuid, $this->eligible($ride));
        $this->assertNull($ride->fresh()->driver_id);

        $admin = $this->actingAs($this->admin, 'api')->getJson('/api/admin/compliance')->assertOk();
        $row = collect($admin->json('data.rows'))->firstWhere('name', 'Chauffeur '.$this->expiring->full_name);
        $this->assertTrue($row['blocked']);
        $this->assertEquals('auto', $row['block_source']);

        Mail::assertQueued(ComplianceNoticeMail::class, fn ($m) => $m->hasTo($this->expiring->email));
    }

    public function test_a_blocked_driver_is_not_told_about_rides_that_become_available(): void
    {
        $this->enforce();
        $this->cardExpiresIn(2);
        $this->travel(3)->days();
        $this->checkExpiry();

        $ride = $this->ride();
        $ride->update(['status' => 'pending']);
        Mail::fake();
        $this->actingAs($this->admin, 'api')->postJson("/api/rides/{$ride->uuid}/activate")->assertOk();

        Mail::assertQueued(\App\Mail\RideAvailableMail::class, fn ($m) => $m->hasTo($this->healthy->email));
        Mail::assertNotQueued(\App\Mail\RideAvailableMail::class, fn ($m) => $m->hasTo($this->expiring->email));
    }

    public function test_unblocked_and_legacy_lcp_drivers_are_unaffected_in_enforce_mode(): void
    {
        $this->enforce();
        $this->cardExpiresIn(2);
        $this->travel(3)->days();
        $this->checkExpiry();

        // The legacy driver has no document at all and no expiry date: reported, never blocked.
        $this->assertNull($this->blockedAt($this->legacy));
        $this->assertNull($this->blockedAt($this->healthy));

        $ride = $this->ride();
        $this->assertEqualsCanonicalizing([$this->healthy->uuid, $this->legacy->uuid], $this->eligible($ride));
        $this->assign($this->legacy, $ride)->assertOk();
        $this->assertEquals($this->legacy->driverProfile->id, $ride->fresh()->driver_id);

        $second = $this->ride();
        $this->claim($this->healthy, $second)->assertOk();
        $this->assertEquals('assigned', $second->fresh()->status);
    }

    public function test_a_document_without_expiry_date_never_blocks(): void
    {
        $this->enforce();
        $this->sendDocument($this->legacy, 'vtc_card', null)->assertOk();
        $this->travel(400)->days();
        $this->checkExpiry();

        $this->assertNull($this->blockedAt($this->legacy));
    }

    public function test_uploading_a_valid_replacement_lifts_the_automatic_block(): void
    {
        $this->enforce();
        $this->cardExpiresIn(2);
        $this->travel(3)->days();
        $this->checkExpiry();
        $this->assertNotNull($this->blockedAt($this->expiring));

        // Still expired: the old card alone does not unblock.
        $this->checkExpiry();
        $this->assertNotNull($this->blockedAt($this->expiring));

        $this->sendDocument($this->expiring, 'vtc_card', now()->addYear())->assertOk();

        $this->assertNull($this->blockedAt($this->expiring));
        $this->claim($this->expiring, $this->ride())->assertOk();
        $this->assertContains('Blocage levé', $this->titles($this->expiring));
    }

    public function test_a_replacement_that_is_itself_expired_does_not_unblock(): void
    {
        $this->enforce();
        $this->cardExpiresIn(2);
        $this->travel(3)->days();
        $this->checkExpiry();

        $this->sendDocument($this->expiring, 'vtc_card', now()->subDay())->assertOk();

        $this->assertNotNull($this->blockedAt($this->expiring));
    }

    public function test_admin_blocks_survive_the_daily_run_and_only_an_admin_lifts_them(): void
    {
        $this->enforce();
        $this->actingAs($this->admin, 'api')->postJson('/api/admin/compliance/block', [
            'kind' => 'lcp_driver', 'id' => (string) $this->healthy->driverProfile->id, 'reason' => 'Comportement',
        ])->assertOk();

        $this->checkExpiry();
        $this->sendDocument($this->healthy, 'vtc_card', now()->addYears(2))->assertOk();
        $this->assertNotNull($this->blockedAt($this->healthy));
        $this->claim($this->healthy, $this->ride())->assertStatus(403);

        $this->actingAs($this->admin, 'api')->postJson('/api/admin/compliance/unblock', [
            'kind' => 'lcp_driver', 'id' => (string) $this->healthy->driverProfile->id,
        ])->assertOk();
        $this->assertNull($this->blockedAt($this->healthy));
        $this->claim($this->healthy, $this->ride())->assertOk();
    }

    public function test_a_blocked_societe_stops_its_employed_drivers_until_its_document_is_renewed(): void
    {
        $this->enforce();
        $company = Company::create([
            'uuid' => (string) Str::uuid(), 'legal_name' => 'Taxi SAS', 'registration_number' => '99999999900011',
            'email' => 'sas@example.com', 'address' => '1 rue', 'postal_code' => '75001', 'city' => 'Paris',
            'representative_name' => 'Boss', 'is_verified' => true, 'is_active' => true,
        ]);
        $owner = User::factory()->create(['user_type_id' => UserType::where('name', 'company')->value('id')]);
        $owner->companies()->attach($company->id, ['role' => 'admin', 'is_active' => true, 'joined_at' => now()]);
        $employee = $this->lcpDriver('LIC-EMP', $company);

        $this->sendCompanyDocument($owner, $company, now()->addDays(2))->assertOk();
        $this->travel(3)->days();
        $this->checkExpiry();

        $this->assertNotNull($company->fresh()->blocked_at);
        $this->claim($employee, $this->ride())->assertStatus(403);
        $this->assertNotContains($employee->uuid, $this->eligible($this->ride()));

        $this->sendCompanyDocument($owner, $company, now()->addYear())->assertOk();

        $this->assertNull($company->fresh()->blocked_at);
        $this->claim($employee, $this->ride())->assertOk();
    }

    // ------------------------------------------------------------- Approval

    public function test_approving_an_lcp_driver_needs_valid_documents_only_in_enforce_mode(): void
    {
        $pending = $this->lcpDriver('LIC-NEW', null, false);
        $this->sendDocument($pending, 'vtc_card', now()->subDay())->assertOk();
        $url = "/api/admin/driver-verification/{$pending->uuid}/approve";

        $this->enforce();
        $this->actingAs($this->admin, 'api')->postJson($url)->assertStatus(422)->assertJsonPath('success', false)
            ->assertJsonFragment(['documents' => ['driving_license (manquant)', 'vtc_card (expiré)', 'id_card (manquant)']]);
        $this->assertFalse((bool) $pending->driverProfile->fresh()->is_verified);

        config(['lcp.documents.enforcement' => 'report']);
        $this->actingAs($this->admin, 'api')->postJson($url)->assertOk();
        $this->assertTrue((bool) $pending->driverProfile->fresh()->is_verified);
    }

    // ----------------------------------------------------------------- VTC

    public function test_a_vtc_only_document_blocks_vtc_but_not_the_same_driver_on_lcp_and_needs_an_approved_replacement(): void
    {
        $this->seed(VtcDocumentTypeSeeder::class);
        // The seeder resets the shared LCP types; keep them required with an expiry date.
        foreach (['driving_license', 'id_card', 'vtc_card'] as $name) {
            DocumentType::where('name', $name)->update(['is_required' => true, 'requires_expiry_date' => true, 'is_active' => true]);
        }
        $berline = VtcCategory::create(['code' => 'berline', 'name' => 'Berline', 'max_passengers' => 4, 'max_luggage' => 3]);
        $this->enforce();

        $provider = $this->healthy;
        $uuid = $this->actingAs($provider, 'api')->postJson('/api/vtc/provider', [
            'legal_name' => 'Dupont VTC', 'legal_form' => 'Micro-entreprise', 'siret' => '12345678901234',
            'business_address' => '1 rue de Paris', 'business_postal_code' => '75001', 'business_city' => 'Paris',
            'business_phone' => '+33 6 00 00 00 00', 'activity_departments' => ['75'], 'accept_terms' => true,
        ])->assertOk()->json('data.id');

        $upload = fn (string $type, Carbon $expires) => $this->actingAs($provider, 'api')->post('/api/vtc/provider/documents', [
            'document_type' => $type,
            'file' => $type === 'vtc_profile_photo' ? UploadedFile::fake()->image('p.jpg') : UploadedFile::fake()->create("{$type}.pdf", 100, 'application/pdf'),
            'issued_at' => now()->subWeek()->toDateString(),
            'expires_at' => $expires->toDateString(),
            'document_number' => 'N-'.$type,
        ], ['Accept' => 'application/json']);

        foreach (['vtc_kbis', 'vtc_address_proof', 'vtc_tax_settings', 'driving_license', 'id_card', 'vtc_card', 'vtc_registry_certificate', 'vtc_rir', 'vtc_profile_photo'] as $type) {
            $upload($type, now()->addYear())->assertOk();
        }
        $upload('vtc_rc_pro', now()->addDays(5))->assertOk();   // the only short-lived, VTC-only document
        $this->actingAs($provider, 'api')->postJson('/api/vtc/provider/submit')->assertOk();

        $approveAll = function () use ($uuid) {
            $dossier = $this->actingAs($this->admin, 'api')->getJson("/api/admin/vtc/providers/{$uuid}")->assertOk()->json('data');
            foreach ($dossier['checklist'] as $section) {
                foreach ($section['items'] as $item) {
                    if ($item['document'] && ($item['document']['status'] ?? null) !== 'approved') {
                        $this->actingAs($this->admin, 'api')
                            ->postJson("/api/admin/vtc/documents/{$item['document']['id']}/review", ['decision' => 'approve'])->assertOk();
                    }
                }
            }
        };
        $approveAll();
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/vtc/providers/{$uuid}/activate", ['category_ids' => [$berline->uuid]])->assertOk();
        $status = fn () => $this->actingAs($provider, 'api')->getJson('/api/vtc/provider')->assertOk()->json('data.provider.status');
        $this->assertEquals('active', $status());

        $this->travel(6)->days();
        $this->checkExpiry();

        $this->assertEquals('blocked', $status());
        // Same person, LCP side: untouched.
        $this->assertNull($this->blockedAt($provider));
        $this->claim($provider, $this->ride())->assertOk();

        // A replacement is not enough until the admin approves it.
        $upload('vtc_rc_pro', now()->addYear())->assertOk();
        $this->checkExpiry();
        $this->assertEquals('blocked', $status());

        $approveAll();
        $this->assertEquals('active', $status());
    }
}
