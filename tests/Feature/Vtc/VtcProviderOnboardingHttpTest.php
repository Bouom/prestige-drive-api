<?php

namespace Tests\Feature\Vtc;

use App\Models\Company;
use App\Models\DocumentType;
use App\Models\DriverProfile;
use App\Models\LicenseType;
use App\Models\User;
use App\Models\UserType;
use App\Models\VehicleBrand;
use App\Models\VehicleModel;
use App\Models\VtcCategory;
use Database\Seeders\VtcDocumentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Ticket 04: provider onboarding, driven only through HTTP.
 * Admin decisions read the checklist from the dossier responses.
 */
class VtcProviderOnboardingHttpTest extends TestCase
{
    use RefreshDatabase;

    private User $indep;

    private User $companyUser;

    private User $admin;

    private Company $company;

    private VtcCategory $berline;

    private VtcCategory $electric;

    private VehicleModel $model;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Mail::fake();
        config(['lcp.vtc.enabled' => false, 'lcp.vtc.provider_onboarding_open' => true]);

        $this->seed(VtcDocumentTypeSeeder::class);
        foreach (['driving_license', 'id_card', 'vtc_card'] as $name) {
            DocumentType::updateOrCreate(['name' => $name], [
                'display_name' => $name, 'applies_to' => ['driver'], 'is_required' => true,
                'requires_expiry_date' => true, 'requires_document_number' => false, 'is_active' => true,
            ]);
        }

        $driverType = UserType::firstOrCreate(['name' => 'driver'], ['display_name' => 'Chauffeur', 'is_admin' => false]);
        $companyType = UserType::firstOrCreate(['name' => 'company'], ['display_name' => 'Société', 'is_admin' => false]);
        $adminType = UserType::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin', 'is_admin' => true]);
        $clientType = UserType::firstOrCreate(['name' => 'client'], ['display_name' => 'Client', 'is_admin' => false]);
        $this->clientType = $clientType;

        $this->indep = $this->driver($driverType, 'IND-1');
        $this->admin = User::factory()->create(['user_type_id' => $adminType->id]);

        $this->company = Company::create([
            'uuid' => (string) Str::uuid(), 'legal_name' => 'Flotte SARL', 'registration_number' => '98765432109876',
            'email' => 'flotte@example.com', 'phone' => '0102030405', 'address' => '2 rue X', 'postal_code' => '75002',
            'city' => 'Paris', 'country' => 'FR', 'is_active' => true, 'representative_name' => 'Rep', 'representative_position' => 'Gérant',
        ]);
        $this->companyUser = User::factory()->create(['user_type_id' => $companyType->id]);
        $this->companyUser->companies()->attach($this->company->id, ['role' => 'owner', 'is_active' => true, 'joined_at' => now()]);

        $this->berline = VtcCategory::create(['code' => 'berline', 'name' => 'Berline', 'max_passengers' => 4, 'max_luggage' => 3]);
        $this->electric = VtcCategory::create(['code' => 'electrique', 'name' => 'Électrique', 'max_passengers' => 4, 'max_luggage' => 3, 'is_electric_only' => true]);

        $brand = VehicleBrand::create(['name' => 'Mercedes-Benz', 'slug' => 'mercedes-benz', 'is_active' => true]);
        $this->model = VehicleModel::create(['vehicle_brand_id' => $brand->id, 'name' => 'Classe E', 'slug' => 'classe-e', 'is_active' => true]);
    }

    private UserType $clientType;

    private function driver(UserType $type, string $licence, ?Company $company = null): User
    {
        $user = User::factory()->create(['user_type_id' => $type->id]);
        DriverProfile::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $user->id,
            'license_type_id' => LicenseType::firstOrCreate(['code' => 'B'], ['name' => 'Permis B', 'is_active' => true])->id,
            'license_number' => $licence,
            'employment_type' => $company ? 'company_employed' : 'independent',
            'company_id' => $company?->id,
        ]);

        return $user;
    }

    private function legal(array $over = []): array
    {
        return array_merge([
            'legal_name' => 'Dupont VTC', 'legal_form' => 'Micro-entreprise', 'siret' => '12345678901234',
            'business_address' => '1 rue de Paris', 'business_postal_code' => '75001', 'business_city' => 'Paris',
            'business_phone' => '+33 6 00 00 00 00', 'activity_departments' => ['75', '92'], 'accept_terms' => true,
        ], $over);
    }

    private function file(string $type)
    {
        return $type === 'vtc_profile_photo' || str_starts_with($type, 'vtc_photo_')
            ? UploadedFile::fake()->image("{$type}.jpg")
            : UploadedFile::fake()->create("{$type}.pdf", 100, 'application/pdf');
    }

    private function upload(User $as, string $type, array $extra = [])
    {
        return $this->actingAs($as, 'api')->post('/api/vtc/provider/documents', array_merge([
            'document_type' => $type,
            'file' => $this->file($type),
            'issued_at' => now()->subWeek()->toDateString(),
            'expires_at' => now()->addYear()->toDateString(),
            'document_number' => 'N-'.$type,
        ], $extra), ['Accept' => 'application/json']);
    }

    private function dossier(User $as): array
    {
        return $this->actingAs($as, 'api')->getJson('/api/vtc/provider')->assertOk()->json('data.provider');
    }

    private function adminDossier(string $uuid): array
    {
        return $this->actingAs($this->admin, 'api')->getJson("/api/admin/vtc/providers/{$uuid}")->assertOk()->json('data');
    }

    /** Admin decision on every uploaded document of a checklist payload. */
    private function reviewAll(array $checklistItems, string $decision = 'approve'): void
    {
        foreach ($checklistItems as $item) {
            if ($item['document']) {
                $this->actingAs($this->admin, 'api')
                    ->postJson("/api/admin/vtc/documents/{$item['document']['id']}/review", ['decision' => $decision, 'reason' => 'x'])
                    ->assertOk();
            }
        }
    }

    private function reviewDossier(string $uuid, string $decision = 'approve'): void
    {
        foreach ($this->adminDossier($uuid)['checklist'] as $section) {
            $this->reviewAll($section['items'], $decision);
        }
    }

    private const DRIVER_REQUIRED = ['driving_license', 'id_card', 'vtc_card', 'vtc_registry_certificate', 'vtc_rir', 'vtc_profile_photo'];

    private const STATUT_REQUIRED = ['vtc_kbis', 'vtc_address_proof', 'vtc_rc_pro', 'vtc_tax_settings'];

    private function completeIndependent(): string
    {
        $uuid = $this->actingAs($this->indep, 'api')->postJson('/api/vtc/provider', $this->legal())
            ->assertOk()->json('data.id');
        foreach (array_merge(self::STATUT_REQUIRED, self::DRIVER_REQUIRED) as $type) {
            $this->upload($this->indep, $type)->assertOk();
        }

        return $uuid;
    }

    private function activate(string $uuid, array $cats = null)
    {
        return $this->actingAs($this->admin, 'api')->postJson("/api/admin/vtc/providers/{$uuid}/activate", [
            'category_ids' => $cats ?? [$this->berline->uuid],
        ]);
    }

    // --------------------------------------------------------- Enrolment

    public function test_independent_driver_enrols_once_as_independent(): void
    {
        $this->actingAs($this->indep, 'api')->getJson('/api/vtc/provider')
            ->assertOk()->assertJsonPath('data.enrol_as', 'independent')->assertJsonPath('data.provider', null);

        $this->actingAs($this->indep, 'api')->postJson('/api/vtc/provider', $this->legal())
            ->assertOk()->assertJsonPath('data.provider_type', 'independent')->assertJsonPath('data.status', 'draft');

        $this->actingAs($this->indep, 'api')->postJson('/api/vtc/provider', $this->legal())->assertStatus(422);
    }

    public function test_enrolment_requires_accepting_the_terms_and_a_valid_siret(): void
    {
        $this->actingAs($this->indep, 'api')->postJson('/api/vtc/provider', $this->legal(['accept_terms' => false]))->assertStatus(422);
        $this->actingAs($this->indep, 'api')->postJson('/api/vtc/provider', $this->legal(['siret' => '123']))->assertStatus(422);
    }

    public function test_a_client_account_cannot_enrol(): void
    {
        $client = User::factory()->create(['user_type_id' => $this->clientType->id]);
        $this->actingAs($client, 'api')->postJson('/api/vtc/provider', $this->legal())->assertStatus(422);
    }

    public function test_societe_enrols_as_company_and_needs_a_gerant(): void
    {
        $this->actingAs($this->companyUser, 'api')->getJson('/api/vtc/provider')
            ->assertJsonPath('data.enrol_as', 'company');

        $uuid = $this->actingAs($this->companyUser, 'api')->postJson('/api/vtc/provider', $this->legal(['legal_name' => null, 'siret' => null]))
            ->assertOk()->assertJsonPath('data.provider_type', 'company')
            ->assertJsonPath('data.legal.legal_name', 'Flotte SARL')
            ->assertJsonPath('data.legal.siret', '98765432109876')
            ->json('data.id');

        foreach (self::STATUT_REQUIRED as $type) {
            $this->upload($this->companyUser, $type)->assertOk();
        }
        // No gérant yet: dossier refused.
        $this->actingAs($this->companyUser, 'api')->postJson('/api/vtc/provider/submit')
            ->assertStatus(422)->assertJsonFragment(['success' => false]);

        $gerant = $this->actingAs($this->companyUser, 'api')->postJson('/api/vtc/provider/associates', [
            'role' => 'gerant', 'last_name' => 'Martin', 'first_name' => 'Paul', 'person_type' => 'physique',
        ])->assertOk()->json('data.associates.0.id');

        // Gérant documents still missing.
        $this->actingAs($this->companyUser, 'api')->postJson('/api/vtc/provider/submit')->assertStatus(422);

        foreach (['vtc_associate_id', 'vtc_associate_address_proof'] as $type) {
            $this->upload($this->companyUser, $type, ['associate_id' => $gerant])->assertOk();
        }
        $this->actingAs($this->companyUser, 'api')->postJson('/api/vtc/provider/submit')
            ->assertOk()->assertJsonPath('data.status', 'under_review');

        $this->assertEquals('under_review', $this->adminDossier($uuid)['status']);
    }

    public function test_only_a_societe_has_associates(): void
    {
        $this->actingAs($this->indep, 'api')->postJson('/api/vtc/provider', $this->legal())->assertOk();
        $this->actingAs($this->indep, 'api')->postJson('/api/vtc/provider/associates', [
            'role' => 'associe', 'last_name' => 'X',
        ])->assertStatus(422);
    }

    public function test_societe_manages_associates_and_cannot_touch_another_societes(): void
    {
        $this->actingAs($this->companyUser, 'api')->postJson('/api/vtc/provider', $this->legal())->assertOk();
        $id = $this->actingAs($this->companyUser, 'api')->postJson('/api/vtc/provider/associates', [
            'role' => 'associe', 'last_name' => 'Durand', 'share_percent' => 30,
        ])->assertOk()->json('data.associates.0.id');

        $this->actingAs($this->companyUser, 'api')->putJson("/api/vtc/provider/associates/{$id}", ['share_percent' => 40])
            ->assertOk()->assertJsonPath('data.associates.0.share_percent', 40);

        // Another société cannot reach it.
        $otherCompany = Company::create([
            'uuid' => (string) Str::uuid(), 'legal_name' => 'Autre SA', 'registration_number' => '11111111111111',
            'email' => 'a@example.com', 'phone' => '0102030406', 'address' => '3 rue Y', 'postal_code' => '75003',
            'city' => 'Paris', 'country' => 'FR', 'is_active' => true, 'representative_name' => 'Rep', 'representative_position' => 'Gérant',
        ]);
        $other = User::factory()->create(['user_type_id' => UserType::where('name', 'company')->value('id')]);
        $other->companies()->attach($otherCompany->id, ['role' => 'owner', 'is_active' => true, 'joined_at' => now()]);
        $this->actingAs($other, 'api')->postJson('/api/vtc/provider', $this->legal())->assertOk();
        $this->actingAs($other, 'api')->deleteJson("/api/vtc/provider/associates/{$id}")->assertNotFound();

        $this->actingAs($this->companyUser, 'api')->deleteJson("/api/vtc/provider/associates/{$id}")
            ->assertOk()->assertJsonPath('data.associates', []);
    }

    public function test_societe_enrols_its_own_drivers_only(): void
    {
        $driverType = UserType::where('name', 'driver')->first();
        $employee = $this->driver($driverType, 'EMP-1', $this->company);
        $employeeProfileId = $employee->driverProfile->id;

        // An employed driver cannot enrol himself.
        $this->actingAs($employee, 'api')->getJson('/api/vtc/provider')->assertJsonPath('data.enrol_as', null);
        $this->actingAs($employee, 'api')->postJson('/api/vtc/provider', $this->legal())->assertStatus(422);

        $this->actingAs($this->companyUser, 'api')->postJson('/api/vtc/provider', $this->legal())->assertOk();

        // Someone else's driver is refused.
        $this->actingAs($this->companyUser, 'api')
            ->postJson('/api/vtc/provider/drivers/'.$this->indep->driverProfile->id)->assertStatus(422);

        $res = $this->actingAs($this->companyUser, 'api')->postJson("/api/vtc/provider/drivers/{$employeeProfileId}")->assertOk();
        $this->assertEquals('draft', $res->json('data.0.vtc.status'));

        // Twice: refused.
        $this->actingAs($this->companyUser, 'api')->postJson("/api/vtc/provider/drivers/{$employeeProfileId}")->assertStatus(422);

        // The driver now sees his own enrolment, as a company driver without vehicles.
        $this->assertEquals('company_driver', $this->dossier($employee)['provider_type']);
        $this->actingAs($employee, 'api')->postJson('/api/vtc/provider/vehicles', [])->assertStatus(422);
    }

    public function test_company_driver_documents_are_sent_by_the_societe_and_activation_needs_an_active_societe(): void
    {
        $employee = $this->driver(UserType::where('name', 'driver')->first(), 'EMP-2', $this->company);
        $this->actingAs($this->companyUser, 'api')->postJson('/api/vtc/provider', $this->legal())->assertOk();
        $list = $this->actingAs($this->companyUser, 'api')
            ->postJson('/api/vtc/provider/drivers/'.$employee->driverProfile->id)->assertOk();
        $driverProviderId = $list->json('data.0.vtc.id');

        foreach (self::DRIVER_REQUIRED as $type) {
            $this->upload($this->companyUser, $type, ['driver_provider_id' => $driverProviderId])->assertOk();
        }
        $this->actingAs($employee, 'api')->postJson('/api/vtc/provider/submit')->assertOk();
        $this->reviewDossier($driverProviderId);

        // Société not active yet: the driver cannot be activated.
        $this->activate($driverProviderId)->assertStatus(422);
    }

    // --------------------------------------------------------- Documents

    public function test_uploads_are_validated_and_listed_on_the_dossier(): void
    {
        $this->actingAs($this->indep, 'api')->postJson('/api/vtc/provider', $this->legal())->assertOk();

        // Wrong format for a PDF-only type, missing expiry, unknown type.
        $this->upload($this->indep, 'vtc_kbis', ['file' => UploadedFile::fake()->create('x.exe', 10)])->assertStatus(422);
        $this->upload($this->indep, 'vtc_rc_pro', ['expires_at' => null])->assertStatus(422);
        $this->upload($this->indep, 'nope')->assertStatus(422);
        // A vehicle document without a vehicle.
        $this->upload($this->indep, 'vtc_vehicle_registration')->assertStatus(422);
        // An associate document for an independent.
        $this->upload($this->indep, 'vtc_associate_id')->assertStatus(422);

        $this->upload($this->indep, 'vtc_kbis')->assertOk();
        $statut = collect($this->dossier($this->indep)['checklist'])->firstWhere('key', 'statut');
        $kbis = collect($statut['items'])->firstWhere('type', 'vtc_kbis');
        $this->assertEquals('pending', $kbis['status']);
        $this->assertNotNull($kbis['document']['id']);
    }

    public function test_cannot_submit_or_edit_a_dossier_under_review_and_cannot_resubmit(): void
    {
        $uuid = $this->completeIndependent();
        $this->actingAs($this->indep, 'api')->postJson('/api/vtc/provider/submit')->assertOk();
        $this->actingAs($this->indep, 'api')->postJson('/api/vtc/provider/submit')->assertStatus(422);
        $this->actingAs($this->indep, 'api')->putJson('/api/vtc/provider', ['siret' => '99999999999999'])->assertStatus(422);
        $this->assertEquals('12345678901234', $this->adminDossier($uuid)['legal']['siret']);
    }

    public function test_per_document_approve_and_refuse_with_reason(): void
    {
        $uuid = $this->completeIndependent();
        $this->actingAs($this->indep, 'api')->postJson('/api/vtc/provider/submit')->assertOk();

        $statut = collect($this->adminDossier($uuid)['checklist'])->firstWhere('key', 'statut')['items'];
        $kbis = collect($statut)->firstWhere('type', 'vtc_kbis')['document']['id'];
        $rc = collect($statut)->firstWhere('type', 'vtc_rc_pro')['document']['id'];

        // A refusal needs a reason.
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/vtc/documents/{$kbis}/review", ['decision' => 'reject'])->assertStatus(422);

        $this->actingAs($this->admin, 'api')->postJson("/api/admin/vtc/documents/{$kbis}/review", ['decision' => 'approve'])->assertOk();
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/vtc/documents/{$rc}/review", ['decision' => 'reject', 'reason' => 'Illisible'])->assertOk();

        $items = collect($this->adminDossier($uuid)['checklist'])->firstWhere('key', 'statut')['items'];
        $this->assertEquals('approved', collect($items)->firstWhere('type', 'vtc_kbis')['status']);
        $rcItem = collect($items)->firstWhere('type', 'vtc_rc_pro');
        $this->assertEquals('rejected', $rcItem['status']);
        $this->assertEquals('Illisible', $rcItem['document']['rejection_reason']);

        // The driver sees the refusal and re-uploads: the new upload is pending again.
        $this->upload($this->indep, 'vtc_rc_pro')->assertOk();
        $items = collect($this->dossier($this->indep)['checklist'])->firstWhere('key', 'statut')['items'];
        $this->assertEquals('pending', collect($items)->firstWhere('type', 'vtc_rc_pro')['status']);
    }

    public function test_only_admins_can_review_documents_and_activate(): void
    {
        $uuid = $this->completeIndependent();
        $doc = collect($this->dossier($this->indep)['checklist'][0]['items'])->firstWhere('type', 'vtc_kbis')['document']['id'];

        $this->actingAs($this->indep, 'api')->postJson("/api/admin/vtc/documents/{$doc}/review", ['decision' => 'approve'])->assertStatus(403);
        $this->actingAs($this->indep, 'api')->postJson("/api/admin/vtc/providers/{$uuid}/activate", ['category_ids' => [$this->berline->uuid]])->assertStatus(403);
        $this->actingAs($this->indep, 'api')->getJson('/api/admin/vtc/providers')->assertStatus(403);
    }

    // -------------------------------------------------------- Activation

    public function test_activation_refused_until_all_documents_are_approved_then_sets_categories(): void
    {
        $uuid = $this->completeIndependent();
        $this->actingAs($this->indep, 'api')->postJson('/api/vtc/provider/submit')->assertOk();

        $this->activate($uuid)->assertStatus(422);

        // All but one approved: still refused.
        $items = collect($this->adminDossier($uuid)['checklist'])->flatMap(fn ($s) => $s['items'])->all();
        $this->reviewAll(array_slice($items, 1));
        $this->activate($uuid)->assertStatus(422);
        $this->assertNotEmpty($this->adminDossier($uuid)['activation_blockers']);

        $this->reviewAll(array_slice($items, 0, 1));
        $this->assertEmpty($this->adminDossier($uuid)['activation_blockers']);

        // A category is mandatory.
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/vtc/providers/{$uuid}/activate", ['category_ids' => []])->assertStatus(422);

        $this->activate($uuid)->assertOk()->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.categories.0.code', 'berline');
    }

    public function test_activation_refused_when_an_approved_document_has_expired(): void
    {
        $uuid = $this->completeIndependent();
        $this->actingAs($this->indep, 'api')->postJson('/api/vtc/provider/submit')->assertOk();
        $this->reviewDossier($uuid);

        $this->travel(2)->years();

        $this->activate($uuid)->assertStatus(422);
        $this->assertNotEmpty($this->adminDossier($uuid)['activation_blockers']);
    }

    public function test_categories_can_be_changed_per_provider(): void
    {
        $uuid = $this->completeIndependent();
        $this->actingAs($this->indep, 'api')->postJson('/api/vtc/provider/submit')->assertOk();
        $this->reviewDossier($uuid);
        $this->activate($uuid)->assertOk();

        $this->actingAs($this->admin, 'api')->putJson("/api/admin/vtc/providers/{$uuid}/categories", [
            'category_ids' => [$this->berline->uuid, $this->electric->uuid],
        ])->assertOk()->assertJsonCount(2, 'data.categories');

        $this->actingAs($this->admin, 'api')->putJson("/api/admin/vtc/providers/{$uuid}/categories", [
            'category_ids' => [$this->electric->uuid],
        ])->assertOk()->assertJsonCount(1, 'data.categories')->assertJsonPath('data.categories.0.code', 'electrique');

        $this->actingAs($this->admin, 'api')->putJson("/api/admin/vtc/providers/{$uuid}/categories", [
            'category_ids' => ['00000000-0000-0000-0000-000000000000'],
        ])->assertStatus(422);
    }

    public function test_reject_then_resubmit_and_block(): void
    {
        $uuid = $this->completeIndependent();
        $this->actingAs($this->indep, 'api')->postJson('/api/vtc/provider/submit')->assertOk();

        $this->actingAs($this->admin, 'api')->postJson("/api/admin/vtc/providers/{$uuid}/reject", ['reason' => 'Dossier flou'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertEquals('Dossier flou', $this->dossier($this->indep)['rejection_reason']);

        $this->actingAs($this->indep, 'api')->postJson('/api/vtc/provider/submit')->assertOk()->assertJsonPath('data.status', 'under_review');

        $this->actingAs($this->admin, 'api')->postJson("/api/admin/vtc/providers/{$uuid}/block", ['reason' => 'Fraude'])
            ->assertOk()->assertJsonPath('data.status', 'blocked');
        // A blocked provider cannot be activated again without full compliance, and not unprompted here.
        $this->reviewDossier($uuid);
        $this->activate($uuid)->assertOk()->assertJsonPath('data.status', 'active');
    }

    // ---------------------------------------------------------- Vehicles

    private function vehiclePayload(array $over = []): array
    {
        return array_merge([
            'vehicle_model_id' => $this->model->id, 'license_plate' => 'ab-123-cd', 'first_registration_year' => 2022,
            'color' => 'Noir', 'fuel_type' => 'hybrid', 'transmission' => 'automatic',
            'passenger_capacity' => 4, 'luggage_capacity' => 3, 'body_type' => 'berline',
        ], $over);
    }

    private function addVehicle(User $as, array $over = []): string
    {
        return $this->actingAs($as, 'api')->postJson('/api/vtc/provider/vehicles', $this->vehiclePayload($over))
            ->assertOk()->assertJsonPath('data.status', 'pending_review')->json('data.id');
    }

    private const VEHICLE_REQUIRED = ['vtc_vehicle_rc_insurance', 'vtc_vehicle_paid_transport_insurance', 'vtc_vehicle_registration',
        'vtc_photo_front', 'vtc_photo_rear', 'vtc_photo_left', 'vtc_photo_right', 'vtc_photo_roof'];

    private function vehicleItems(string $providerUuid, string $vehicleId): array
    {
        return collect($this->adminDossier($providerUuid)['vehicles'])->firstWhere('id', $vehicleId)['checklist'];
    }

    private function validateVehicle(string $vehicleId, array $cats = null)
    {
        return $this->actingAs($this->admin, 'api')->postJson("/api/admin/vtc/vehicles/{$vehicleId}/validate", [
            'category_ids' => $cats ?? [$this->berline->uuid],
        ]);
    }

    public function test_vehicle_with_documents_and_five_photos_is_validated_with_categories(): void
    {
        $this->actingAs($this->indep, 'api')->postJson('/api/vtc/provider', $this->legal())->assertOk();
        $provider = $this->dossier($this->indep)['id'];
        $vid = $this->addVehicle($this->indep);

        // A duplicate plate is refused, wrong body type too.
        $this->actingAs($this->indep, 'api')->postJson('/api/vtc/provider/vehicles', $this->vehiclePayload())->assertStatus(422);
        $this->actingAs($this->indep, 'api')->postJson('/api/vtc/provider/vehicles', $this->vehiclePayload(['license_plate' => 'ZZ-111-ZZ', 'body_type' => 'tank']))->assertStatus(422);

        // Nothing uploaded: refused.
        $this->validateVehicle($vid)->assertStatus(422);

        foreach (self::VEHICLE_REQUIRED as $type) {
            $this->upload($this->indep, $type, ['vehicle_id' => $vid])->assertOk();
        }
        $items = $this->vehicleItems($provider, $vid);
        $photos = collect($items)->filter(fn ($i) => str_starts_with($i['type'], 'vtc_photo_'));
        $this->assertCount(5, $photos);
        $this->assertTrue($photos->every(fn ($i) => $i['status'] === 'pending'));

        // Uploaded but unapproved: refused. Refuse one photo: still refused.
        $this->validateVehicle($vid)->assertStatus(422);
        $this->reviewAll(array_filter($items, fn ($i) => $i['type'] !== 'vtc_photo_roof'));
        $roof = collect($items)->firstWhere('type', 'vtc_photo_roof')['document']['id'];
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/vtc/documents/{$roof}/review", ['decision' => 'reject', 'reason' => 'Plaque non visible'])->assertOk();
        $this->validateVehicle($vid)->assertStatus(422);

        // Replacement photo approved: now valid; categories are required.
        $this->upload($this->indep, 'vtc_photo_roof', ['vehicle_id' => $vid])->assertOk();
        $this->reviewAll(collect($this->vehicleItems($provider, $vid))->where('type', 'vtc_photo_roof')->all());
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/vtc/vehicles/{$vid}/validate", ['category_ids' => []])->assertStatus(422);

        $res = $this->validateVehicle($vid)->assertOk();
        $vehicle = collect($res->json('data.vehicles'))->firstWhere('id', $vid);
        $this->assertEquals('validated', $vehicle['status']);
        $this->assertEquals([$this->berline->uuid], array_column($vehicle['categories'], 'id'));
        $this->assertEquals('AB-123-CD', $vehicle['vehicle']['license_plate']);
    }

    public function test_vehicle_validation_refused_when_a_document_has_expired(): void
    {
        $this->actingAs($this->indep, 'api')->postJson('/api/vtc/provider', $this->legal())->assertOk();
        $provider = $this->dossier($this->indep)['id'];
        $vid = $this->addVehicle($this->indep);
        foreach (self::VEHICLE_REQUIRED as $type) {
            $this->upload($this->indep, $type, ['vehicle_id' => $vid])->assertOk();
        }
        $this->reviewAll($this->vehicleItems($provider, $vid));
        $this->travel(2)->years();
        $this->validateVehicle($vid)->assertStatus(422);
    }

    public function test_electric_category_only_for_electric_vehicles_and_categories_can_be_reset(): void
    {
        $this->actingAs($this->indep, 'api')->postJson('/api/vtc/provider', $this->legal())->assertOk();
        $provider = $this->dossier($this->indep)['id'];
        $vid = $this->addVehicle($this->indep); // hybrid
        foreach (self::VEHICLE_REQUIRED as $type) {
            $this->upload($this->indep, $type, ['vehicle_id' => $vid])->assertOk();
        }
        $this->reviewAll($this->vehicleItems($provider, $vid));

        $this->validateVehicle($vid, [$this->electric->uuid])->assertStatus(422);
        $this->validateVehicle($vid, [$this->berline->uuid])->assertOk();

        // Re-validating replaces the vehicle's categories.
        $other = VtcCategory::create(['code' => 'van', 'name' => 'Van', 'max_passengers' => 7, 'max_luggage' => 6]);
        $res = $this->validateVehicle($vid, [$other->uuid])->assertOk();
        $cats = collect($res->json('data.vehicles'))->firstWhere('id', $vid)['categories'];
        $this->assertCount(1, $cats);
        $this->assertEquals($other->uuid, $cats[0]['id']);
    }

    public function test_vehicle_can_be_refused_blocked_and_removed_by_its_owner_only(): void
    {
        $this->actingAs($this->indep, 'api')->postJson('/api/vtc/provider', $this->legal())->assertOk();
        $provider = $this->dossier($this->indep)['id'];
        $vid = $this->addVehicle($this->indep);

        $this->actingAs($this->admin, 'api')->postJson("/api/admin/vtc/vehicles/{$vid}/reject", ['reason' => 'Photos floues'])
            ->assertOk();
        $v = collect($this->adminDossier($provider)['vehicles'])->firstWhere('id', $vid);
        $this->assertEquals('rejected', $v['status']);

        $this->actingAs($this->admin, 'api')->postJson("/api/admin/vtc/vehicles/{$vid}/reject", ['reason' => 'Fraude', 'block' => true])->assertOk();
        $this->assertEquals('blocked', collect($this->adminDossier($provider)['vehicles'])->firstWhere('id', $vid)['status']);

        // Another provider cannot remove it.
        $other = $this->driver(UserType::where('name', 'driver')->first(), 'IND-2');
        $this->actingAs($other, 'api')->postJson('/api/vtc/provider', $this->legal(['siret' => '11111111111111']))->assertOk();
        $this->actingAs($other, 'api')->deleteJson("/api/vtc/provider/vehicles/{$vid}")->assertNotFound();

        $this->actingAs($this->indep, 'api')->deleteJson("/api/vtc/provider/vehicles/{$vid}")->assertOk();
        $this->assertCount(0, $this->dossier($this->indep)['vehicles']);
    }

    public function test_societe_adds_vehicles_with_documents(): void
    {
        $this->actingAs($this->companyUser, 'api')->postJson('/api/vtc/provider', $this->legal())->assertOk();
        $vid = $this->addVehicle($this->companyUser);
        $this->upload($this->companyUser, 'vtc_vehicle_registration', ['vehicle_id' => $vid])->assertOk();
        $this->assertCount(1, $this->dossier($this->companyUser)['vehicles']);
    }

    public function test_flag_off_does_not_hide_onboarding_but_hides_client_routes(): void
    {
        config(['lcp.vtc.enabled' => false]);
        $this->actingAs($this->indep, 'api')->getJson('/api/vtc/provider')->assertOk();
        $this->getJson('/api/vtc/categories')->assertNotFound();
    }
}
