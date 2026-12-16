<?php

namespace App\Services;

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\VtcCompanyAssociate;
use App\Models\VtcProviderProfile;
use App\Models\VtcVehicleProfile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Which documents a VTC provider or vehicle needs, and where each one stands.
 *
 * The rule (decision Q5): an account or a vehicle can be activated only when
 * every required document is approved and not expired — no role overrides it.
 * A checklist item's status is that of the latest upload of its type:
 *
 *   missing  — never sent
 *   pending  — sent, awaiting admin review
 *   approved — validated by admin and still valid
 *   rejected — refused by admin (reason attached)
 *   expired  — approved once, expiry date passed
 */
class VtcComplianceService
{
    /** Statut documents, owned by the provider profile. */
    public const STATUT_TYPES = ['vtc_kbis', 'vtc_address_proof', 'vtc_rc_pro', 'vtc_tax_settings'];

    /** Driver documents, owned by the driver_profile (LCP types reused). */
    public const DRIVER_TYPES = [
        'driving_license', 'id_card', 'vtc_card',
        'vtc_registry_certificate', 'vtc_rir', 'vtc_profile_photo',
        'vtc_card_visit_certificate', 'vtc_license_visit_certificate',
    ];

    public const ASSOCIATE_TYPES = ['vtc_associate_id', 'vtc_associate_address_proof'];

    public const VEHICLE_TYPES = [
        'vtc_vehicle_rc_insurance', 'vtc_vehicle_paid_transport_insurance', 'vtc_vehicle_registration', 'vtc_macaron',
        'vtc_photo_front', 'vtc_photo_rear', 'vtc_photo_left', 'vtc_photo_right', 'vtc_photo_roof',
    ];

    /** "de moins de 3 mois": checked on the issue date at upload. */
    public const MAX_AGE_MONTHS = [
        'vtc_kbis' => 3,
        'vtc_address_proof' => 3,
        'vtc_associate_address_proof' => 3,
    ];

    /** @var Collection<string, DocumentType>|null */
    private ?Collection $types = null;

    /**
     * Full checklist of a provider, grouped in sections.
     *
     * @return array<int, array{key: string, title: string, owner: array, items: array}>
     */
    public function providerChecklist(VtcProviderProfile $provider): array
    {
        $sections = [];

        if ($provider->hasStatut()) {
            $sections[] = [
                'key' => 'statut',
                'title' => 'Statut de l\'entreprise',
                'owner' => ['type' => 'provider', 'id' => $provider->uuid],
                'items' => $this->checklist($provider, self::STATUT_TYPES),
            ];
        }

        if ($provider->hasDriverDocuments() && $provider->driverProfile) {
            $sections[] = [
                'key' => 'driver',
                'title' => 'Documents du chauffeur',
                'owner' => ['type' => 'driver', 'id' => $provider->uuid],
                'items' => $this->checklist($provider->driverProfile, self::DRIVER_TYPES),
            ];
        }

        if ($provider->provider_type === 'company') {
            foreach ($provider->associates as $associate) {
                $sections[] = [
                    'key' => 'associate:'.$associate->uuid,
                    'title' => (VtcCompanyAssociate::ROLE_LABELS[$associate->role] ?? $associate->role).' — '.$associate->fullName(),
                    'owner' => ['type' => 'associate', 'id' => $associate->uuid],
                    'items' => $this->checklist($associate, self::ASSOCIATE_TYPES),
                ];
            }
        }

        return $sections;
    }

    /**
     * What still blocks the provider, as French sentences. Empty = compliant.
     *
     * @return string[]
     */
    public function providerBlockers(VtcProviderProfile $provider, bool $forSubmission = false): array
    {
        $blockers = [];

        foreach ($this->providerChecklist($provider) as $section) {
            foreach ($section['items'] as $item) {
                if (! $item['required']) {
                    continue;
                }
                $ok = $forSubmission
                    ? in_array($item['status'], ['pending', 'approved'], true)
                    : $item['status'] === 'approved';
                if (! $ok) {
                    $blockers[] = "{$section['title']} : {$item['label']} ({$this->statusLabel($item['status'])})";
                }
            }
        }

        if ($provider->hasStatut()) {
            foreach (['legal_name' => 'dénomination', 'legal_form' => 'forme juridique', 'siret' => 'SIRET', 'business_address' => 'adresse', 'business_phone' => 'téléphone'] as $field => $label) {
                if (blank($provider->{$field})) {
                    $blockers[] = "Statut : {$label} manquant(e)";
                }
            }
            if (empty($provider->activity_departments)) {
                $blockers[] = 'Statut : zone d\'activité (départements) manquante';
            }
        }

        if ($provider->provider_type === 'company' && ! $provider->associates->contains('role', 'gerant')) {
            $blockers[] = 'Le gérant de la société doit être renseigné';
        }

        if ($provider->provider_type === 'company_driver' && ! $forSubmission && ! $provider->companyProvider()?->isActive()) {
            $blockers[] = 'La société employeur doit être validée pour le service VTC';
        }

        return $blockers;
    }

    public function vehicleChecklist(VtcVehicleProfile $vehicle): array
    {
        return $this->checklist($vehicle, self::VEHICLE_TYPES);
    }

    /**
     * @return string[]
     */
    public function vehicleBlockers(VtcVehicleProfile $vehicle, bool $forSubmission = false): array
    {
        return collect($this->vehicleChecklist($vehicle))
            ->filter(fn ($item) => $item['required'])
            ->reject(fn ($item) => $forSubmission
                ? in_array($item['status'], ['pending', 'approved'], true)
                : $item['status'] === 'approved')
            ->map(fn ($item) => "{$item['label']} ({$this->statusLabel($item['status'])})")
            ->values()
            ->all();
    }

    /**
     * Vehicle state for display, derived from its documents unless an admin
     * decision (validated / rejected / blocked) applies.
     */
    public function vehicleDisplayStatus(VtcVehicleProfile $vehicle): string
    {
        if (in_array($vehicle->status, ['blocked', 'rejected'], true)) {
            return $vehicle->status;
        }

        $items = collect($this->vehicleChecklist($vehicle))->where('required', true);

        if ($items->contains('status', 'rejected')) {
            return 'non_compliant';
        }
        if ($items->contains(fn ($i) => in_array($i['status'], ['missing', 'expired'], true))) {
            return 'missing_documents';
        }
        if ($vehicle->status === 'validated' && $items->every(fn ($i) => $i['status'] === 'approved')) {
            return 'validated';
        }

        return 'pending_review';
    }

    /**
     * Which owner a document type belongs to: provider | driver | associate | vehicle.
     */
    public function ownerKindFor(string $typeName): ?string
    {
        return match (true) {
            in_array($typeName, self::STATUT_TYPES, true) => 'provider',
            in_array($typeName, self::DRIVER_TYPES, true) => 'driver',
            in_array($typeName, self::ASSOCIATE_TYPES, true) => 'associate',
            in_array($typeName, self::VEHICLE_TYPES, true) => 'vehicle',
            default => null,
        };
    }

    public function type(string $name): ?DocumentType
    {
        return $this->types()->get($name);
    }

    /**
     * @param  string[]  $typeNames
     */
    private function checklist(Model $owner, array $typeNames): array
    {
        $latest = Document::where('documentable_type', $owner::class)
            ->where('documentable_id', $owner->getKey())
            ->whereHas('documentType', fn ($q) => $q->whereIn('name', $typeNames))
            ->with('documentType')
            ->orderByDesc('id')
            ->get()
            ->unique(fn (Document $d) => $d->documentType->name)
            ->keyBy(fn (Document $d) => $d->documentType->name);

        return collect($typeNames)
            ->map(fn ($name) => $this->types()->get($name))
            ->filter()
            ->map(function (DocumentType $type) use ($latest) {
                $document = $latest->get($type->name);

                return [
                    'type' => $type->name,
                    'document_type_id' => $type->id,
                    'label' => $type->display_name,
                    'required' => (bool) $type->is_required,
                    'requires_expiry_date' => (bool) $type->requires_expiry_date,
                    'requires_document_number' => (bool) $type->requires_document_number,
                    'max_age_months' => self::MAX_AGE_MONTHS[$type->name] ?? null,
                    'allowed_file_types' => $type->allowed_file_types,
                    'status' => $this->documentStatus($document),
                    'document' => $document ? $this->presentDocument($document) : null,
                ];
            })
            ->values()
            ->all();
    }

    public function documentStatus(?Document $document): string
    {
        if (! $document) {
            return 'missing';
        }

        if ($document->expires_at && $document->expires_at->endOfDay()->isPast()) {
            return 'expired';
        }

        return match ($document->status) {
            'approved' => 'approved',
            'rejected' => 'rejected',
            'expired' => 'expired',
            default => 'pending',
        };
    }

    public function presentDocument(Document $document): array
    {
        return [
            'id' => $document->uuid,
            'file_name' => $document->file_name,
            'file_url' => app(FileStorageService::class)->getDocumentUrl($document),
            'mime_type' => $document->mime_type,
            'document_number' => $document->document_number,
            'issued_at' => $document->issued_at?->toDateString(),
            'expires_at' => $document->expires_at?->toDateString(),
            'status' => $document->status,
            'rejection_reason' => $document->rejection_reason,
            'verified_at' => $document->verified_at?->toIso8601String(),
            'uploaded_at' => $document->created_at?->toIso8601String(),
        ];
    }

    private function statusLabel(string $status): string
    {
        return [
            'missing' => 'manquant',
            'pending' => 'en attente de vérification',
            'approved' => 'validé',
            'rejected' => 'non conforme',
            'expired' => 'expiré',
        ][$status] ?? $status;
    }

    /** @return Collection<string, DocumentType> */
    private function types(): Collection
    {
        return $this->types ??= DocumentType::whereIn('name', array_merge(
            self::STATUT_TYPES, self::DRIVER_TYPES, self::ASSOCIATE_TYPES, self::VEHICLE_TYPES
        ))->get()->keyBy('name');
    }
}
