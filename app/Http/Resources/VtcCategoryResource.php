<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class VtcCategoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isAdmin = (bool) $request->user('api')?->isAdmin();

        return [
            'id' => $this->uuid,
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'max_passengers' => $this->max_passengers,
            'max_luggage' => $this->max_luggage,
            'image_url' => $this->image_url,
            'is_electric_only' => $this->is_electric_only,
            'allows_brand_choice' => $this->allows_brand_choice,
            'allows_mise_a_disposition' => $this->allows_mise_a_disposition,
            'is_popular' => $this->is_popular,
            'is_active' => $this->is_active,
            'sort_order' => $this->sort_order,

            'brand_options' => $this->whenLoaded('brandSupplements', fn () => $this->brandSupplements
                ->filter(fn ($s) => $isAdmin || ($s->is_active && $this->allows_brand_choice))
                ->map(fn ($s) => [
                    'id' => $s->id,
                    'vehicle_brand_id' => $s->vehicle_brand_id,
                    'vehicle_brand_name' => $s->vehicleBrand?->name,
                    'amount' => (float) $s->amount,
                    'is_active' => $s->is_active,
                ])
                ->sortBy('vehicle_brand_name')
                ->values()),

            // Pricing parameters are internal.
            'pricing_rule' => $this->when($isAdmin, fn () => $this->pricingRule ? [
                'multiplier' => (float) $this->pricingRule->multiplier,
                'base_fee' => (float) $this->pricingRule->base_fee,
                'rate_per_km' => $this->pricingRule->rate_per_km !== null ? (float) $this->pricingRule->rate_per_km : null,
                'minimum_fare' => $this->pricingRule->minimum_fare !== null ? (float) $this->pricingRule->minimum_fare : null,
                'included_minutes' => $this->pricingRule->included_minutes,
                'rate_per_extra_minute' => $this->pricingRule->rate_per_extra_minute !== null ? (float) $this->pricingRule->rate_per_extra_minute : null,
                'commission_rate' => $this->pricingRule->commission_rate !== null ? (float) $this->pricingRule->commission_rate : null,
                'effective' => [
                    'rate_per_km' => $this->pricingRule->effectiveRatePerKm(),
                    'minimum_fare' => $this->pricingRule->effectiveMinimumFare(),
                    'included_minutes' => $this->pricingRule->effectiveIncludedMinutes(),
                    'rate_per_extra_minute' => $this->pricingRule->effectiveRatePerExtraMinute(),
                    'commission_rate' => $this->pricingRule->effectiveCommissionRate(),
                ],
                'updated_at' => $this->pricingRule->updated_at?->toIso8601String(),
            ] : null),
        ];
    }
}
