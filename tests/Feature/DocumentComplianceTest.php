<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\DriverProfile;
use App\Models\LicenseType;
use App\Models\User;
use App\Models\UserType;
use App\Services\DocumentComplianceService;
use App\Services\DriverMatchingService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class DocumentComplianceTest extends TestCase
{
    use RefreshDatabase;

    private DriverProfile $driver;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['lcp.documents.enforcement' => 'report', 'lcp.documents.enforce_from' => null, 'lcp.documents.expiry_warning_days' => 60]);

        foreach (['driving_license' => true, 'vtc_card' => true, 'id_card' => true] as $name => $expiry) {
            DocumentType::updateOrCreate(['name' => $name], [
                'display_name' => $name, 'applies_to' => ['driver'], 'is_required' => true,
                'requires_expiry_date' => $expiry, 'is_active' => true,
            ]);
        }
        DocumentType::updateOrCreate(['name' => 'company_insurance'], [
            'display_name' => 'Assurance société', 'applies_to' => ['company'], 'is_required' => true,
            'requires_expiry_date' => true, 'is_active' => true,
        ]);

        $driverType = UserType::firstOrCreate(['name' => 'driver'], ['display_name' => 'Chauffeur', 'is_admin' => false]);
        $adminType = UserType::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'is_admin' => true]);
        $license = LicenseType::firstOrCreate(['code' => 'B'], ['name' => 'Permis B', 'is_active' => true]);

        $this->admin = User::factory()->create(['user_type_id' => $adminType->id]);
        $this->driver = DriverProfile::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => User::factory()->create(['user_type_id' => $driverType->id])->id,
            'license_type_id' => $license->id,
            'license_number' => 'LIC-COMP-1',
            'employment_type' => 'independent',
            'is_verified' => true,
            'iban' => 'FR7630006000011234567890189',
        ]);

        // A full, valid set of documents…
        foreach (['driving_license', 'vtc_card', 'id_card'] as $type) {
            $this->document($this->driver, $type, now()->addYear()->toDateString());
        }
    }

    private function document(Model $owner, string $type, ?string $expiresAt): Document
    {
        return Document::create([
            'documentable_type' => $owner::class,
            'documentable_id' => $owner->getKey(),
            'document_type_id' => DocumentType::where('name', $type)->value('id'),
            'file_name' => "{$type}.pdf",
            'file_path' => "documents/{$type}.pdf",
            'expires_at' => $expiresAt,
            'status' => 'pending',
        ]);
    }

    private function run_(): array
    {
        return app(DocumentComplianceService::class)->run();
    }

    public function test_report_mode_lists_but_never_blocks(): void
    {
        $this->document($this->driver, 'vtc_card', now()->subDay()->toDateString());

        $stats = $this->run_();

        $this->assertEquals('report', $stats['mode']);
        $this->assertNull($this->driver->fresh()->blocked_at);
        $row = collect(app(DocumentComplianceService::class)->report())->firstWhere('kind', 'lcp_driver');
        $this->assertNotEmpty($row['expired']);
    }

    public function test_enforce_mode_blocks_then_lifts_once_a_valid_document_is_back(): void
    {
        config(['lcp.documents.enforcement' => 'enforce']);
        $this->document($this->driver, 'vtc_card', now()->subDay()->toDateString());

        $this->run_();
        $driver = $this->driver->fresh();
        $this->assertNotNull($driver->blocked_at);
        $this->assertEquals('auto', $driver->block_source);
        $this->assertTrue($driver->isBlocked());
        $this->assertFalse(app(DriverMatchingService::class)->eligibleDriversForRide(new \App\Models\Ride([
            'scheduled_at' => now()->addDay(), 'estimated_duration_min' => 30,
        ]))->pluck('driver.id')->contains($driver->id));

        // Renewed document: the newest upload is what counts.
        $this->document($this->driver, 'vtc_card', now()->addYear()->toDateString());
        $this->run_();

        $this->assertNull($this->driver->fresh()->blocked_at);
    }

    public function test_missing_documents_are_reported_not_blocked(): void
    {
        config(['lcp.documents.enforcement' => 'enforce']);
        Document::where('documentable_id', $this->driver->id)->whereHas('documentType', fn ($q) => $q->where('name', 'id_card'))->delete();

        $this->run_();

        $this->assertNull($this->driver->fresh()->blocked_at);
    }

    public function test_admin_blocks_are_never_lifted_automatically(): void
    {
        config(['lcp.documents.enforcement' => 'enforce']);
        $this->driver->update(['blocked_at' => now(), 'block_reason' => 'Comportement', 'block_source' => 'admin']);

        $this->run_();

        $this->assertNotNull($this->driver->fresh()->blocked_at);
    }

    public function test_enforce_from_ends_the_grace_period_by_itself(): void
    {
        config(['lcp.documents.enforce_from' => now()->addDays(30)->toDateString()]);
        $this->assertEquals('report', app(DocumentComplianceService::class)->mode());

        config(['lcp.documents.enforce_from' => now()->subDay()->toDateString()]);
        $this->assertEquals('enforce', app(DocumentComplianceService::class)->mode());
    }

    public function test_a_blocked_company_stops_its_employed_drivers(): void
    {
        config(['lcp.documents.enforcement' => 'enforce']);
        $company = Company::create([
            'legal_name' => 'Taxi SAS', 'registration_number' => '99999999900011', 'email' => 'sas@example.com',
            'address' => '1 rue', 'postal_code' => '75001', 'city' => 'Paris', 'representative_name' => 'Boss',
            'is_verified' => true,
        ]);
        $this->driver->update(['employment_type' => 'company_employed', 'company_id' => $company->id]);
        $this->document($company, 'company_insurance', now()->subDay()->toDateString());

        $this->run_();

        $this->assertNotNull($company->fresh()->blocked_at);
        $this->assertTrue($this->driver->fresh()->isBlocked());
        $this->assertFalse(DriverProfile::operational()->whereKey($this->driver->id)->exists());
    }

    public function test_expiry_warning_is_sent_once(): void
    {
        $doc = $this->document($this->driver, 'driving_license', now()->addDays(30)->toDateString());

        $this->assertEquals(1, $this->run_()['alerts']);
        $this->assertNotNull($doc->fresh()->expiry_notification_sent_at);
        $this->assertEquals(0, $this->run_()['alerts']);
    }

    public function test_approval_needs_valid_documents_only_in_enforce_mode(): void
    {
        $this->driver->update(['is_verified' => false]);
        $this->document($this->driver, 'vtc_card', now()->subDay()->toDateString());
        $uuid = $this->driver->user->uuid;

        config(['lcp.documents.enforcement' => 'enforce']);
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/driver-verification/{$uuid}/approve")->assertStatus(422);

        config(['lcp.documents.enforcement' => 'report']);
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/driver-verification/{$uuid}/approve")->assertOk();
    }
}
