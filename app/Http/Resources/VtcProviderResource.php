<?php

namespace App\Http\Resources;

use App\Models\VtcCompanyAssociate;
use App\Models\VtcProviderProfile;
use App\Services\VtcComplianceService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Pass `detailed: true` for the full dossier (checklist, associates,
 * vehicles); lists only need the summary.
 *
 * @mixin VtcProviderProfile
 */
class VtcProviderResource extends JsonResource
{
    public function __construct($resource, private bool $detailed = false)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        $compliance = app(VtcComplianceService::class);
        $user = $this->provider_type === 'company' ? null : $this->driverProfile?->user;

        $summary = [
            'id' => $this->uuid,
            'provider_type' => $this->provider_type,
            'status' => $this->status,
            'display_name' => $this->displayName(),
            'contact' => [
                'email' => $user?->email ?? $this->company?->email,
                'phone' => $user?->phone ?? $this->business_phone ?? $this->company?->phone,
            ],
            'company' => $this->company ? ['id' => $this->company->uuid, 'name' => $this->company->legal_name] : null,
            'categories' => $this->categories->map(fn ($c) => ['id' => $c->uuid, 'code' => $c->code, 'name' => $c->name])->values(),
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'activated_at' => $this->activated_at?->toIso8601String(),
            'rejection_reason' => $this->rejection_reason,
            'block_reason' => $this->block_reason,
            'created_at' => $this->created_at?->toIso8601String(),
        ];

        if (! $this->detailed) {
            return $summary;
        }

        $this->loadMissing(['associates', 'vehicles.vehicle.vehicleModel.vehicleBrand', 'vehicles.categories']);

        return array_merge($summary, [
            'legal' => [
                'legal_name' => $this->legal_name,
                'initials' => $this->initials,
                'legal_form' => $this->legal_form,
                'siret' => $this->siret,
                'rcs_number' => $this->rcs_number,
                'rcs_city' => $this->rcs_city,
                'business_address' => $this->business_address,
                'business_postal_code' => $this->business_postal_code,
                'business_city' => $this->business_city,
                'business_phone' => $this->business_phone,
                'activity_departments' => $this->activity_departments ?? [],
            ],
            'driver' => $user ? [
                'id' => $user->uuid,
                'full_name' => $user->full_name,
                'avatar_url' => $user->avatar_url,
            ] : null,
            'associates' => $this->associates->map(fn (VtcCompanyAssociate $a) => [
                'id' => $a->uuid,
                'role' => $a->role,
                'role_label' => VtcCompanyAssociate::ROLE_LABELS[$a->role] ?? $a->role,
                'person_type' => $a->person_type,
                'first_name' => $a->first_name,
                'last_name' => $a->last_name,
                'birth_date' => $a->birth_date?->toDateString(),
                'birth_place' => $a->birth_place,
                'address' => $a->address,
                'postal_code' => $a->postal_code,
                'city' => $a->city,
                'phone' => $a->phone,
                'share_percent' => $a->share_percent !== null ? (float) $a->share_percent : null,
            ])->values(),
            'checklist' => $compliance->providerChecklist($this->resource),
            'submission_blockers' => $compliance->providerBlockers($this->resource, forSubmission: true),
            'activation_blockers' => $compliance->providerBlockers($this->resource),
            'vehicles' => VtcVehicleProfileResource::collection($this->vehicles),
            'can_add_vehicles' => $this->provider_type !== 'company_driver',
        ]);
    }
}
