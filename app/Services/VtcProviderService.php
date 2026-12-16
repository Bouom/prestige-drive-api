<?php

namespace App\Services;

use App\Models\Document;
use App\Models\User;
use App\Models\VtcCompanyAssociate;
use App\Models\VtcProviderProfile;
use App\Models\VtcVehicleProfile;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Enrolment, documents and admin decisions for VTC providers and vehicles.
 * Every activation goes through VtcComplianceService: nothing is activated
 * while a required document is missing, pending, rejected or expired.
 */
class VtcProviderService
{
    public function __construct(
        private VtcComplianceService $compliance,
        private FileStorageService $files,
        private NotificationService $notifications,
    ) {}

    /**
     * The VTC enrolment a user acts on, if any: his own (independent or
     * company driver) or his société's.
     */
    public function providerFor(User $user): ?VtcProviderProfile
    {
        if ($user->isCompany()) {
            $companyId = $user->companies()->value('companies.id');

            return $companyId
                ? VtcProviderProfile::where('provider_type', 'company')->where('company_id', $companyId)->first()
                : null;
        }

        return $user->driverProfile
            ? VtcProviderProfile::where('driver_profile_id', $user->driverProfile->id)->first()
            : null;
    }

    /**
     * @throws DomainException
     */
    public function enrol(User $user, array $data): VtcProviderProfile
    {
        if ($this->providerFor($user)) {
            throw new DomainException('Vous êtes déjà inscrit au service VTC.');
        }

        if ($user->isCompany()) {
            $company = $user->companies()->first();
            if (! $company) {
                throw new DomainException('Aucune société n\'est rattachée à votre compte.');
            }

            return VtcProviderProfile::create(array_merge($data, [
                'provider_type' => 'company',
                'company_id' => $company->id,
                'legal_name' => $data['legal_name'] ?? $company->legal_name,
                'siret' => $data['siret'] ?? $company->registration_number,
                'status' => 'draft',
                'terms_accepted_at' => now(),
            ]));
        }

        $driver = $user->driverProfile;
        if (! $driver) {
            throw new DomainException('Créez d\'abord votre profil chauffeur pour rejoindre le service VTC.');
        }

        // An employed driver is enrolled by his société, not on his own.
        if ($driver->employment_type === 'company_employed' && $driver->company_id) {
            throw new DomainException('Votre société doit vous inscrire au service VTC depuis son espace.');
        }

        // A chauffeur indépendant cannot add other drivers — his account is personal.
        return VtcProviderProfile::create(array_merge($data, [
            'provider_type' => 'independent',
            'driver_profile_id' => $driver->id,
            'status' => 'draft',
            'terms_accepted_at' => now(),
        ]));
    }

    /**
     * A société enrols one of its drivers (spec: "ajouter un chauffeur").
     *
     * @throws DomainException
     */
    public function enrolCompanyDriver(VtcProviderProfile $company, int $driverProfileId): VtcProviderProfile
    {
        $driver = $company->company->drivers()->whereKey($driverProfileId)->first();
        if (! $driver) {
            throw new DomainException('Ce chauffeur n\'appartient pas à votre société.');
        }

        if (VtcProviderProfile::where('driver_profile_id', $driver->id)->exists()) {
            throw new DomainException('Ce chauffeur est déjà inscrit au service VTC.');
        }

        return VtcProviderProfile::create([
            'provider_type' => 'company_driver',
            'driver_profile_id' => $driver->id,
            'company_id' => $company->company_id,
            'status' => 'draft',
            'terms_accepted_at' => now(),
        ]);
    }

    /**
     * Store a document on the right owner after checking it against its type.
     *
     * @throws DomainException
     */
    public function uploadDocument(Model $owner, string $typeName, UploadedFile $file, array $meta): Document
    {
        $type = $this->compliance->type($typeName);
        if (! $type) {
            throw new DomainException('Type de document inconnu.');
        }

        $extension = strtolower($file->getClientOriginalExtension());
        if ($type->allowed_file_types && ! in_array($extension, $type->allowed_file_types, true)) {
            throw new DomainException('Format accepté : '.implode(', ', $type->allowed_file_types).'.');
        }

        if ($type->requires_expiry_date) {
            if (empty($meta['expires_at'])) {
                throw new DomainException('La date d\'expiration est obligatoire pour ce document.');
            }
            if (Carbon::parse($meta['expires_at'])->endOfDay()->isPast()) {
                throw new DomainException('Ce document est déjà expiré.');
            }
        }

        if ($type->requires_document_number && empty($meta['document_number'])) {
            throw new DomainException('Le numéro du document est obligatoire.');
        }

        $maxAge = VtcComplianceService::MAX_AGE_MONTHS[$typeName] ?? null;
        if ($maxAge) {
            if (empty($meta['issued_at'])) {
                throw new DomainException('La date d\'émission est obligatoire pour ce document.');
            }
            if (Carbon::parse($meta['issued_at'])->lt(now()->subMonths($maxAge)->startOfDay())) {
                throw new DomainException("Ce document doit dater de moins de {$maxAge} mois.");
            }
        }

        return DB::transaction(function () use ($owner, $type, $file, $meta) {
            $previous = Document::where('documentable_type', $owner::class)
                ->where('documentable_id', $owner->getKey())
                ->where('document_type_id', $type->id)
                ->orderByDesc('id')
                ->first();

            $document = $this->files->uploadDocument($file, $owner, $type->id, [
                'issued_at' => $meta['issued_at'] ?? null,
                'expires_at' => $meta['expires_at'] ?? null,
                'document_number' => $meta['document_number'] ?? null,
            ]);

            $document->update([
                'status' => 'pending',
                'version' => ($previous?->version ?? 0) + 1,
                'replaces_document_id' => $previous?->id,
                'metadata' => ['service' => 'vtc'],
            ]);

            // The vehicle's insurance window follows its RC circulation document.
            if ($owner instanceof VtcVehicleProfile && $type->name === 'vtc_vehicle_rc_insurance') {
                $owner->update([
                    'insurance_valid_from' => $meta['issued_at'] ?? null,
                    'insurance_valid_until' => $meta['expires_at'] ?? null,
                ]);
            }

            return $document;
        });
    }

    /**
     * @throws DomainException with the list of what is missing
     */
    public function submit(VtcProviderProfile $provider): void
    {
        if (! in_array($provider->status, ['draft', 'rejected'], true)) {
            throw new DomainException('Votre dossier a déjà été transmis.');
        }

        $blockers = $this->compliance->providerBlockers($provider->load('associates'), forSubmission: true);
        if ($blockers) {
            throw new DomainException('Dossier incomplet : '.implode(' ; ', $blockers));
        }

        $provider->update(['status' => 'under_review', 'submitted_at' => now(), 'rejection_reason' => null]);

        $this->notifications->notifyAdmin('vtc_provider_submitted', 'Dossier prestataire VTC à vérifier', [
            'Prestataire' => $provider->displayName(),
            'Type' => ['independent' => 'Chauffeur indépendant', 'company' => 'Société', 'company_driver' => 'Chauffeur de société'][$provider->provider_type],
        ]);
    }

    // ------------------------------------------------------------- Admin

    public function reviewDocument(Document $document, bool $approve, ?string $reason, User $admin): void
    {
        $document->update([
            'status' => $approve ? 'approved' : 'rejected',
            'verified_at' => now(),
            'verified_by' => $admin->id,
            'rejection_reason' => $approve ? null : $reason,
        ]);

        if (! $approve) {
            $user = $this->userOwning($document);
            if ($user) {
                $this->notifications->sendVtcProviderNotice(
                    $user,
                    'Document non conforme',
                    'Le document « '.$document->documentType?->display_name.' » a été refusé'.($reason ? ' : '.$reason : '.').' Merci d\'en envoyer un nouveau.'
                );
            }
        }
    }

    /**
     * @param  int[]  $categoryIds
     *
     * @throws DomainException
     */
    public function activate(VtcProviderProfile $provider, array $categoryIds, User $admin): void
    {
        if (empty($categoryIds)) {
            throw new DomainException('Choisissez au moins une catégorie de courses pour ce prestataire.');
        }

        $blockers = $this->compliance->providerBlockers($provider->load('associates'));
        if ($blockers) {
            throw new DomainException('Activation impossible : '.implode(' ; ', $blockers));
        }

        DB::transaction(function () use ($provider, $categoryIds, $admin) {
            $provider->categories()->sync($categoryIds);
            $provider->update([
                'status' => 'active',
                'reviewed_at' => now(),
                'reviewed_by' => $admin->id,
                'activated_at' => $provider->activated_at ?? now(),
                'rejection_reason' => null,
                'blocked_at' => null,
                'block_reason' => null,
                'block_source' => null,
            ]);
        });

        $this->noticeToProvider($provider, 'Compte VTC activé', 'Votre compte prestataire VTC est actif. Vous pouvez désormais voir et choisir les courses.');
    }

    public function reject(VtcProviderProfile $provider, string $reason, User $admin): void
    {
        $provider->update([
            'status' => 'rejected',
            'reviewed_at' => now(),
            'reviewed_by' => $admin->id,
            'rejection_reason' => $reason,
        ]);

        $this->noticeToProvider($provider, 'Dossier VTC à compléter', 'Votre dossier prestataire VTC n\'a pas été validé : '.$reason);
    }

    public function block(VtcProviderProfile $provider, string $reason): void
    {
        $provider->update(['status' => 'blocked', 'blocked_at' => now(), 'block_reason' => $reason, 'block_source' => 'admin']);
        $this->noticeToProvider($provider, 'Compte VTC bloqué', 'Votre compte prestataire VTC est bloqué : '.$reason);
    }

    /**
     * @param  int[]  $categoryIds
     *
     * @throws DomainException
     */
    public function validateVehicle(VtcVehicleProfile $vehicle, array $categoryIds, User $admin): void
    {
        if (empty($categoryIds)) {
            throw new DomainException('Placez le véhicule dans au moins une catégorie.');
        }

        $blockers = $this->compliance->vehicleBlockers($vehicle);
        if ($blockers) {
            throw new DomainException('Validation impossible : '.implode(' ; ', $blockers));
        }

        $vehicle->loadMissing('vehicle');
        $electricOnly = \App\Models\VtcCategory::whereIn('id', $categoryIds)->where('is_electric_only', true)->exists();
        if ($electricOnly && $vehicle->vehicle?->fuel_type !== 'electric') {
            throw new DomainException('Seul un véhicule 100 % électrique peut être placé dans la catégorie Électrique.');
        }

        DB::transaction(function () use ($vehicle, $categoryIds, $admin) {
            $vehicle->categories()->sync($categoryIds);
            $vehicle->update([
                'status' => 'validated',
                'validated_at' => now(),
                'validated_by' => $admin->id,
                'rejection_reason' => null,
                'blocked_at' => null,
                'block_reason' => null,
                'block_source' => null,
            ]);
        });

        $this->noticeToProvider($vehicle->provider, 'Véhicule validé', 'Votre véhicule '.$vehicle->vehicle?->license_plate.' est validé pour le service VTC.');
    }

    public function rejectVehicle(VtcVehicleProfile $vehicle, string $reason): void
    {
        $vehicle->update(['status' => 'rejected', 'rejection_reason' => $reason]);
        $this->noticeToProvider($vehicle->provider, 'Véhicule non validé', 'Votre véhicule '.$vehicle->vehicle?->license_plate.' n\'a pas été validé : '.$reason);
    }

    public function blockVehicle(VtcVehicleProfile $vehicle, string $reason): void
    {
        $vehicle->update(['status' => 'blocked', 'blocked_at' => now(), 'block_reason' => $reason, 'block_source' => 'admin']);
        $this->noticeToProvider($vehicle->provider, 'Véhicule bloqué', 'Votre véhicule '.$vehicle->vehicle?->license_plate.' est bloqué : '.$reason);
    }

    /** The account holder: the driver, or the société's first user. */
    public function accountHolder(VtcProviderProfile $provider): ?User
    {
        return $provider->provider_type === 'company'
            ? $provider->company?->users()->first()
            : $provider->driverProfile?->user;
    }

    private function noticeToProvider(?VtcProviderProfile $provider, string $title, string $message): void
    {
        $user = $provider ? $this->accountHolder($provider) : null;
        if ($user) {
            $this->notifications->sendVtcProviderNotice($user, $title, $message);
        }
    }

    private function userOwning(Document $document): ?User
    {
        $owner = $document->documentable;

        return match (true) {
            $owner instanceof VtcProviderProfile => $this->accountHolder($owner),
            $owner instanceof VtcCompanyAssociate => $owner->provider ? $this->accountHolder($owner->provider) : null,
            $owner instanceof VtcVehicleProfile => $owner->provider ? $this->accountHolder($owner->provider) : null,
            $owner instanceof \App\Models\DriverProfile => $owner->user,
            default => null,
        };
    }
}
