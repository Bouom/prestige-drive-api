<?php

namespace App\Http\Controllers\Api\Vtc;

use App\Http\Controllers\Api\BaseController;
use App\Http\Resources\VtcProviderResource;
use App\Http\Resources\VtcVehicleProfileResource;
use App\Models\Vehicle;
use App\Models\VtcCompanyAssociate;
use App\Models\VtcProviderProfile;
use App\Models\VtcVehicleProfile;
use App\Services\VtcComplianceService;
use App\Services\VtcProviderService;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The provider's own VTC space: enrolment, statut, documents, associés,
 * vehicles, and (for a société) enrolling its drivers.
 */
class VtcProviderController extends BaseController
{
    /** Vehicle body type → the closest existing vehicles.vehicle_class value. */
    private const CLASS_FOR_BODY = [
        'citadine' => 'economy',
        'break' => 'economy',
        'suv' => 'business',
        'berline' => 'business',
        'van' => 'van',
        'autre' => 'economy',
    ];

    public function __construct(
        private VtcProviderService $providers,
        private VtcComplianceService $compliance,
    ) {}

    /**
     * Current enrolment (null when not enrolled) and how the user may enrol.
     *
     * @tags VTC - Prestataire
     *
     * @authenticated
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $provider = $this->providers->providerFor($user);

        $enrolAs = match (true) {
            $provider !== null => null,
            $user->isCompany() => 'company',
            $user->driverProfile && ! ($user->driverProfile->employment_type === 'company_employed' && $user->driverProfile->company_id) => 'independent',
            default => null,
        };

        return $this->sendResponse([
            'provider' => $provider ? new VtcProviderResource($provider, detailed: true) : null,
            'enrol_as' => $enrolAs,
            'enrol_hint' => $provider || $enrolAs ? null : ($user->driverProfile
                ? 'Votre société doit vous inscrire au service VTC depuis son espace.'
                : 'Le service VTC est réservé aux chauffeurs et aux sociétés. Créez d\'abord votre profil chauffeur.'),
        ], 'Espace prestataire VTC.');
    }

    /**
     * @tags VTC - Prestataire
     *
     * @authenticated
     */
    public function enrol(Request $request): JsonResponse
    {
        $data = $request->validate($this->legalRules() + ['accept_terms' => 'accepted']);
        unset($data['accept_terms']);

        try {
            $provider = $this->providers->enrol($request->user(), $data);
        } catch (DomainException $e) {
            return $this->sendError($e->getMessage(), [], 422);
        }

        return $this->sendResponse(new VtcProviderResource($provider, detailed: true), 'Inscription au service VTC enregistrée. Complétez votre dossier.');
    }

    /**
     * Update the statut (forme juridique, SIRET, zone d'activité…).
     *
     * @tags VTC - Prestataire
     *
     * @authenticated
     */
    public function update(Request $request): JsonResponse
    {
        $provider = $this->ownProvider($request);

        if ($provider->status === 'under_review') {
            return $this->sendError('Votre dossier est en cours de vérification et ne peut pas être modifié.', [], 422);
        }

        $provider->update($request->validate($this->legalRules()));

        return $this->sendResponse(new VtcProviderResource($provider->fresh(), detailed: true), 'Informations enregistrées.');
    }

    /**
     * Upload one document of the checklist. The owner follows the type:
     * statut → provider, driver → the driver profile, associate → `associate_id`,
     * vehicle → `vehicle_id`.
     *
     * @tags VTC - Prestataire
     *
     * @authenticated
     */
    public function uploadDocument(Request $request): JsonResponse
    {
        $request->validate([
            'document_type' => 'required|string',
            'file' => 'required|file|max:10240',
            'issued_at' => 'nullable|date|before_or_equal:today',
            'expires_at' => 'nullable|date',
            'document_number' => 'nullable|string|max:100',
            'associate_id' => 'nullable|string',
            'vehicle_id' => 'nullable|string',
            'driver_provider_id' => 'nullable|string',
        ]);

        $provider = $this->ownProvider($request);

        try {
            $owner = $this->documentOwner($provider, $request);
            $this->providers->uploadDocument(
                $owner,
                $request->document_type,
                $request->file('file'),
                $request->only('issued_at', 'expires_at', 'document_number'),
            );
        } catch (DomainException $e) {
            return $this->sendError($e->getMessage(), [], 422);
        }

        return $this->sendResponse(new VtcProviderResource($provider->fresh(), detailed: true), 'Document envoyé.');
    }

    /**
     * Send the dossier for review once every required document is uploaded.
     *
     * @tags VTC - Prestataire
     *
     * @authenticated
     */
    public function submit(Request $request): JsonResponse
    {
        $provider = $this->ownProvider($request);

        try {
            $this->providers->submit($provider);
        } catch (DomainException $e) {
            return $this->sendError($e->getMessage(), [], 422);
        }

        return $this->sendResponse(
            new VtcProviderResource($provider->fresh(), detailed: true),
            'Dossier transmis. Votre compte est en attente de validation.'
        );
    }

    // ------------------------------------------------------- Associés

    /**
     * @tags VTC - Prestataire
     *
     * @authenticated
     */
    public function storeAssociate(Request $request): JsonResponse
    {
        $provider = $this->ownProvider($request);
        if ($provider->provider_type !== 'company') {
            return $this->sendError('Seule une société déclare un gérant et des associés.', [], 422);
        }

        $provider->associates()->create($request->validate($this->associateRules()));

        return $this->sendResponse(new VtcProviderResource($provider->fresh(), detailed: true), 'Personne ajoutée.');
    }

    /**
     * @tags VTC - Prestataire
     *
     * @authenticated
     */
    public function updateAssociate(Request $request, string $uuid): JsonResponse
    {
        $provider = $this->ownProvider($request);
        $associate = $provider->associates()->where('uuid', $uuid)->firstOrFail();
        $associate->update($request->validate($this->associateRules(partial: true)));

        return $this->sendResponse(new VtcProviderResource($provider->fresh(), detailed: true), 'Informations mises à jour.');
    }

    /**
     * @tags VTC - Prestataire
     *
     * @authenticated
     */
    public function destroyAssociate(Request $request, string $uuid): JsonResponse
    {
        $provider = $this->ownProvider($request);
        $provider->associates()->where('uuid', $uuid)->firstOrFail()->delete();

        return $this->sendResponse(new VtcProviderResource($provider->fresh(), detailed: true), 'Personne retirée.');
    }

    // ------------------------------------------------------- Vehicles

    /**
     * Add a vehicle (independent driver or société). Its documents and
     * photos are then uploaded through uploadDocument with `vehicle_id`.
     *
     * @tags VTC - Prestataire
     *
     * @authenticated
     */
    public function storeVehicle(Request $request): JsonResponse
    {
        $provider = $this->ownProvider($request);
        if ($provider->provider_type === 'company_driver') {
            return $this->sendError('Les véhicules sont ajoutés par votre société.', [], 422);
        }

        $data = $request->validate([
            'vehicle_model_id' => 'required|integer|exists:vehicle_models,id',
            'license_plate' => 'required|string|max:20|unique:vehicles,license_plate',
            'vin' => 'nullable|string|size:17|unique:vehicles,vin',
            'first_registration_year' => 'required|integer|min:1990|max:'.(date('Y') + 1),
            'color' => 'required|string|max:50',
            'fuel_type' => 'required|in:gasoline,diesel,electric,hybrid',
            'transmission' => 'required|in:manual,automatic',
            'passenger_capacity' => 'required|integer|min:1|max:8',
            'luggage_capacity' => 'required|integer|min:0|max:20',
            'body_type' => 'required|in:'.implode(',', array_keys(VtcVehicleProfile::BODY_TYPES)),
        ]);

        $vehicleProfile = DB::transaction(function () use ($provider, $data) {
            $vehicle = Vehicle::create([
                'company_id' => $provider->provider_type === 'company' ? $provider->company_id : null,
                'current_driver_id' => $provider->provider_type === 'independent' ? $provider->driver_profile_id : null,
                'vehicle_model_id' => $data['vehicle_model_id'],
                'license_plate' => strtoupper(trim($data['license_plate'])),
                'vin' => $data['vin'] ?? null,
                'year' => $data['first_registration_year'],
                'color' => $data['color'],
                'fuel_type' => $data['fuel_type'],
                'transmission' => $data['transmission'],
                'passenger_capacity' => $data['passenger_capacity'],
                'luggage_capacity' => $data['luggage_capacity'],
                'vehicle_class' => self::CLASS_FOR_BODY[$data['body_type']],
                'is_active' => true,
                'is_available' => false,
                'metadata' => ['service' => 'vtc'],
            ]);

            return VtcVehicleProfile::create([
                'vehicle_id' => $vehicle->id,
                'vtc_provider_profile_id' => $provider->id,
                'body_type' => $data['body_type'],
                'first_registration_year' => $data['first_registration_year'],
                'status' => 'pending_review',
            ]);
        });

        return $this->sendResponse(
            new VtcVehicleProfileResource($vehicleProfile->load(['vehicle.vehicleModel.vehicleBrand', 'categories'])),
            'Véhicule ajouté. Envoyez maintenant ses documents et photos.'
        );
    }

    /**
     * Withdraw a vehicle from the VTC service (the vehicle row is kept).
     *
     * @tags VTC - Prestataire
     *
     * @authenticated
     */
    public function destroyVehicle(Request $request, string $uuid): JsonResponse
    {
        $provider = $this->ownProvider($request);
        $provider->vehicles()->where('uuid', $uuid)->firstOrFail()->delete();

        return $this->sendResponse(new VtcProviderResource($provider->fresh(), detailed: true), 'Véhicule retiré du service VTC.');
    }

    // ------------------------------------------------- Company drivers

    /**
     * The société's drivers and their VTC enrolment.
     *
     * @tags VTC - Prestataire
     *
     * @authenticated
     */
    public function companyDrivers(Request $request): JsonResponse
    {
        $provider = $this->ownProvider($request);
        if ($provider->provider_type !== 'company') {
            return $this->sendError('Réservé aux sociétés.', [], 403);
        }

        $drivers = $provider->company->drivers()->with('user')->get();
        $enrolments = VtcProviderProfile::whereIn('driver_profile_id', $drivers->pluck('id'))->get()->keyBy('driver_profile_id');

        return $this->sendResponse($drivers->map(function ($driver) use ($enrolments) {
            $enrolment = $enrolments->get($driver->id);

            return [
                'driver_profile_id' => $driver->id,
                'full_name' => $driver->user?->full_name,
                'email' => $driver->user?->email,
                'vtc' => $enrolment ? [
                    'id' => $enrolment->uuid,
                    'status' => $enrolment->status,
                    'checklist' => $this->compliance->providerChecklist($enrolment),
                ] : null,
            ];
        })->values(), 'Chauffeurs de la société.');
    }

    /**
     * @tags VTC - Prestataire
     *
     * @authenticated
     */
    public function enrolCompanyDriver(Request $request, int $driverProfileId): JsonResponse
    {
        $provider = $this->ownProvider($request);
        if ($provider->provider_type !== 'company') {
            return $this->sendError('Réservé aux sociétés.', [], 403);
        }

        try {
            $this->providers->enrolCompanyDriver($provider, $driverProfileId);
        } catch (DomainException $e) {
            return $this->sendError($e->getMessage(), [], 422);
        }

        return $this->companyDrivers($request);
    }

    /**
     * A société may send a document for one of its drivers (`driver_provider_id`).
     *
     * @throws DomainException
     */
    private function documentOwner(VtcProviderProfile $provider, Request $request): Model
    {
        $kind = $this->compliance->ownerKindFor($request->document_type);

        return match ($kind) {
            'provider' => $provider->hasStatut()
                ? $provider
                : throw new DomainException('Ce document concerne la société.'),

            'driver' => $this->driverOwner($provider, $request->driver_provider_id),

            'associate' => $provider->provider_type === 'company'
                ? ($provider->associates()->where('uuid', (string) $request->associate_id)->first()
                    ?? throw new DomainException('Précisez le gérant ou l\'associé concerné.'))
                : throw new DomainException('Ce document concerne une société.'),

            'vehicle' => $provider->vehicles()->where('uuid', (string) $request->vehicle_id)->first()
                ?? throw new DomainException('Précisez le véhicule concerné.'),

            default => throw new DomainException('Type de document inconnu.'),
        };
    }

    /**
     * @throws DomainException
     */
    private function driverOwner(VtcProviderProfile $provider, ?string $driverProviderId): Model
    {
        if ($provider->provider_type === 'company') {
            $driverProvider = VtcProviderProfile::where('uuid', (string) $driverProviderId)
                ->where('provider_type', 'company_driver')
                ->where('company_id', $provider->company_id)
                ->first();

            return $driverProvider?->driverProfile
                ?? throw new DomainException('Précisez le chauffeur concerné.');
        }

        return $provider->driverProfile ?? throw new DomainException('Profil chauffeur introuvable.');
    }

    private function ownProvider(Request $request): VtcProviderProfile
    {
        $provider = $this->providers->providerFor($request->user());
        if (! $provider) {
            throw new HttpResponseException($this->sendError('Vous n\'êtes pas inscrit au service VTC.', [], 404));
        }

        return $provider;
    }

    private function legalRules(): array
    {
        return [
            'legal_name' => 'nullable|string|max:255',
            'initials' => 'nullable|string|max:20',
            'legal_form' => 'nullable|in:EI,EIRL,EURL,SARL,SAS,SASU,SA,SNC,Micro-entreprise,Autre',
            'siret' => ['nullable', 'string', 'regex:/^\d{14}$/'],
            'rcs_number' => 'nullable|string|max:50',
            'rcs_city' => 'nullable|string|max:100',
            'business_address' => 'nullable|string|max:255',
            'business_postal_code' => 'nullable|string|max:20',
            'business_city' => 'nullable|string|max:100',
            'business_phone' => 'nullable|string|max:30',
            'activity_departments' => 'nullable|array|max:101',
            'activity_departments.*' => ['string', 'regex:/^(0[1-9]|[1-8]\d|9[0-5]|2A|2B|97[1-6])$/'],
        ];
    }

    private function associateRules(bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'role' => [$required, 'in:'.implode(',', array_keys(VtcCompanyAssociate::ROLE_LABELS))],
            'person_type' => 'sometimes|in:physique,morale',
            'first_name' => 'nullable|string|max:100',
            'last_name' => [$required, 'string', 'max:150'],
            'birth_date' => 'nullable|date|before:today',
            'birth_place' => 'nullable|string|max:150',
            'address' => 'nullable|string|max:255',
            'postal_code' => 'nullable|string|max:20',
            'city' => 'nullable|string|max:100',
            'phone' => 'nullable|string|max:30',
            'share_percent' => 'nullable|numeric|min:0|max:100',
        ];
    }
}
