<?php

namespace Tests\Feature\Vtc;

use App\Models\DriverProfile;
use App\Models\LicenseType;
use App\Models\User;
use App\Models\UserType;
use App\Models\VehicleBrand;
use App\Models\VehicleModel;
use App\Models\VtcCategory;
use App\Models\VtcProviderProfile;
use App\Services\VtcComplianceService;
use Database\Seeders\VtcDocumentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class VtcProviderOnboardingTest extends TestCase
{
    use RefreshDatabase;

    private User $driverUser;

    private User $admin;

    private VtcCategory $berline;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Mail::fake();
        config(['lcp.vtc.enabled' => false, 'lcp.vtc.provider_onboarding_open' => true]);

        $this->seed(VtcDocumentTypeSeeder::class);
        // LCP driver types reused by the VTC checklist.
        foreach (['driving_license', 'id_card', 'vtc_card'] as $name) {
            \App\Models\DocumentType::updateOrCreate(['name' => $name], [
                'display_name' => $name, 'applies_to' => ['driver'], 'is_required' => true,
                'requires_expiry_date' => true, 'requires_document_number' => false, 'is_active' => true,
            ]);
        }

        $driverType = UserType::firstOrCreate(['name' => 'driver'], ['display_name' => 'Chauffeur', 'is_admin' => false]);
        $adminType = UserType::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'is_admin' => true]);
        $license = LicenseType::firstOrCreate(['code' => 'B'], ['name' => 'Permis B', 'is_active' => true]);

        $this->driverUser = User::factory()->create(['user_type_id' => $driverType->id]);
        DriverProfile::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $this->driverUser->id,
            'license_type_id' => $license->id,
            'license_number' => 'LIC-VTC-1',
            'employment_type' => 'independent',
        ]);
        $this->admin = User::factory()->create(['user_type_id' => $adminType->id]);

        $this->berline = VtcCategory::create(['code' => 'berline', 'name' => 'Berline', 'max_passengers' => 4, 'max_luggage' => 3]);
    }

    private function enrol(): VtcProviderProfile
    {
        $this->actingAs($this->driverUser, 'api')->postJson('/api/vtc/provider', [
            'legal_name' => 'Jean Dupont VTC',
            'legal_form' => 'Micro-entreprise',
            'siret' => '12345678901234',
            'business_address' => '1 rue de Paris',
            'business_postal_code' => '75001',
            'business_city' => 'Paris',
            'business_phone' => '+33 6 00 00 00 00',
            'activity_departments' => ['75', '92', '93', '94'],
            'accept_terms' => true,
        ])->assertOk()->assertJsonPath('data.provider_type', 'independent');

        return VtcProviderProfile::firstOrFail();
    }

    private function upload(string $type, array $extra = [])
    {
        $file = in_array($type, ['vtc_profile_photo'], true) || str_starts_with($type, 'vtc_photo_')
            ? UploadedFile::fake()->image("{$type}.jpg")
            : UploadedFile::fake()->create("{$type}.pdf", 100, 'application/pdf');

        return $this->actingAs($this->driverUser, 'api')->post('/api/vtc/provider/documents', array_merge([
            'document_type' => $type,
            'file' => $file,
            'issued_at' => now()->subWeek()->toDateString(),
            'expires_at' => now()->addYear()->toDateString(),
            'document_number' => 'N-'.$type,
        ], $extra), ['Accept' => 'application/json']);
    }

    private function uploadAllRequired(): void
    {
        foreach (['vtc_kbis', 'vtc_address_proof', 'vtc_rc_pro', 'vtc_tax_settings',
            'driving_license', 'id_card', 'vtc_card', 'vtc_registry_certificate', 'vtc_rir', 'vtc_profile_photo'] as $type) {
            $this->upload($type)->assertOk();
        }
    }

    public function test_onboarding_works_before_the_service_opens(): void
    {
        $this->enrol();
        $this->assertEquals('draft', VtcProviderProfile::first()->status);
    }

    public function test_expired_and_stale_documents_are_refused(): void
    {
        $this->enrol();

        $this->upload('vtc_rc_pro', ['expires_at' => now()->subDay()->toDateString()])->assertStatus(422);
        $this->upload('vtc_kbis', ['issued_at' => now()->subMonths(4)->toDateString()])->assertStatus(422);
        $this->upload('vtc_kbis')->assertOk();
    }

    public function test_dossier_cannot_be_submitted_while_documents_are_missing(): void
    {
        $this->enrol();
        $this->upload('vtc_kbis')->assertOk();

        $this->actingAs($this->driverUser, 'api')->postJson('/api/vtc/provider/submit')->assertStatus(422);
    }

    public function test_admin_activates_only_once_every_document_is_approved(): void
    {
        $provider = $this->enrol();
        $this->uploadAllRequired();
        $this->actingAs($this->driverUser, 'api')->postJson('/api/vtc/provider/submit')->assertOk();
        $this->assertEquals('under_review', $provider->fresh()->status);

        $activate = fn () => $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/vtc/providers/{$provider->uuid}/activate", ['category_ids' => [$this->berline->uuid]]);

        // Uploaded but not yet approved: refused, whatever the admin's role.
        $activate()->assertStatus(422);

        $sections = app(VtcComplianceService::class)->providerChecklist($provider->fresh());
        foreach ($sections as $section) {
            foreach ($section['items'] as $item) {
                if ($item['document']) {
                    $this->actingAs($this->admin, 'api')
                        ->postJson("/api/admin/vtc/documents/{$item['document']['id']}/review", ['decision' => 'approve'])
                        ->assertOk();
                }
            }
        }

        $activate()->assertOk()->assertJsonPath('data.status', 'active');
        $this->assertTrue($provider->fresh()->categories->contains($this->berline));
    }

    public function test_a_refused_document_blocks_activation_again(): void
    {
        $provider = $this->enrol();
        $this->upload('vtc_kbis')->assertOk();
        $item = collect(app(VtcComplianceService::class)->providerChecklist($provider)[0]['items'])->firstWhere('type', 'vtc_kbis');

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/vtc/documents/{$item['document']['id']}/review", ['decision' => 'reject', 'reason' => 'Illisible'])
            ->assertOk();

        $item = collect(app(VtcComplianceService::class)->providerChecklist($provider)[0]['items'])->firstWhere('type', 'vtc_kbis');
        $this->assertEquals('rejected', $item['status']);
    }

    public function test_vehicle_validation_requires_its_documents_and_photos(): void
    {
        $provider = $this->enrol();
        $brand = VehicleBrand::create(['name' => 'Mercedes-Benz', 'slug' => 'mercedes-benz', 'is_active' => true]);
        $model = VehicleModel::create(['vehicle_brand_id' => $brand->id, 'name' => 'Classe E', 'slug' => 'classe-e', 'is_active' => true]);

        $vehicleId = $this->actingAs($this->driverUser, 'api')->postJson('/api/vtc/provider/vehicles', [
            'vehicle_model_id' => $model->id,
            'license_plate' => 'ab-123-cd',
            'first_registration_year' => 2022,
            'color' => 'Noir',
            'fuel_type' => 'hybrid',
            'transmission' => 'automatic',
            'passenger_capacity' => 4,
            'luggage_capacity' => 3,
            'body_type' => 'berline',
        ])->assertOk()->json('data.id');

        $validate = fn () => $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/vtc/vehicles/{$vehicleId}/validate", ['category_ids' => [$this->berline->uuid]]);

        $validate()->assertStatus(422);

        foreach (['vtc_vehicle_rc_insurance', 'vtc_vehicle_paid_transport_insurance', 'vtc_vehicle_registration',
            'vtc_photo_front', 'vtc_photo_rear', 'vtc_photo_left', 'vtc_photo_right', 'vtc_photo_roof'] as $type) {
            $this->upload($type, ['vehicle_id' => $vehicleId])->assertOk();
        }

        $vehicle = $provider->vehicles()->firstOrFail();
        foreach (app(VtcComplianceService::class)->vehicleChecklist($vehicle) as $item) {
            if ($item['document']) {
                $this->actingAs($this->admin, 'api')
                    ->postJson("/api/admin/vtc/documents/{$item['document']['id']}/review", ['decision' => 'approve'])
                    ->assertOk();
            }
        }

        $validate()->assertOk();
        $this->assertEquals('validated', $vehicle->fresh()->status);
        $this->assertEquals('AB-123-CD', $vehicle->vehicle->license_plate);
    }
}
