<?php

namespace App\Http\Resources;

use App\Models\VtcVehicleProfile;
use App\Services\VtcComplianceService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin VtcVehicleProfile
 */
class VtcVehicleProfileResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $compliance = app(VtcComplianceService::class);
        $vehicle = $this->vehicle;

        return [
            'id' => $this->uuid,
            'vehicle' => $vehicle ? [
                'id' => $vehicle->uuid,
                'brand' => $vehicle->vehicleModel?->vehicleBrand?->name,
                'brand_id' => $vehicle->vehicleModel?->vehicle_brand_id,
                'model' => $vehicle->vehicleModel?->name,
                'model_id' => $vehicle->vehicle_model_id,
                'license_plate' => $vehicle->license_plate,
                'vin' => $vehicle->vin,
                'year' => $vehicle->year,
                'color' => $vehicle->color,
                'fuel_type' => $vehicle->fuel_type,
                'transmission' => $vehicle->transmission,
                'passenger_capacity' => $vehicle->passenger_capacity,
                'luggage_capacity' => $vehicle->luggage_capacity,
            ] : null,
            'body_type' => $this->body_type,
            'body_type_label' => VtcVehicleProfile::BODY_TYPES[$this->body_type] ?? $this->body_type,
            'first_registration_year' => $this->first_registration_year,
            'insurance_valid_from' => $this->insurance_valid_from?->toDateString(),
            'insurance_valid_until' => $this->insurance_valid_until?->toDateString(),
            'status' => $this->status,
            'display_status' => $compliance->vehicleDisplayStatus($this->resource),
            'rejection_reason' => $this->rejection_reason,
            'block_reason' => $this->block_reason,
            'validated_at' => $this->validated_at?->toIso8601String(),
            'categories' => $this->categories->map(fn ($c) => ['id' => $c->uuid, 'name' => $c->name])->values(),
            'checklist' => $compliance->vehicleChecklist($this->resource),
            'blockers' => $compliance->vehicleBlockers($this->resource),
            'provider' => $this->when(
                (bool) $request->user('api')?->isAdmin() && $this->relationLoaded('provider'),
                fn () => ['id' => $this->provider?->uuid, 'name' => $this->provider?->displayName()]
            ),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
