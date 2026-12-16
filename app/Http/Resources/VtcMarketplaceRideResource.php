<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A ride as offered to drivers: everything needed to decide, never the
 * client's identity or contact (vtc_spec.md §5.7). Wraps one entry of
 * VtcMarketplaceService::offersFor().
 */
class VtcMarketplaceRideResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $ride = $this->resource['ride'];

        return [
            'id' => $ride->uuid,
            'booking_reference' => $ride->booking_reference,
            'scheduled_at' => $ride->scheduled_at->toIso8601String(),
            'requires_date_confirmation' => $ride->requires_date_confirmation,
            'return_type' => $ride->return_type,
            'return_scheduled_at' => $ride->return_scheduled_at?->toIso8601String(),
            'pickup_address' => $ride->pickup_address,
            'dropoff_address' => $ride->dropoff_address,
            'stops' => collect($ride->stops ?? [])->pluck('address')->values(),
            'pricing_mode' => $ride->pricing['pricing_mode'] ?? 'meter',
            'estimated_distance_km' => (float) $ride->estimated_distance_km,
            'estimated_duration_min' => $ride->estimated_duration_min,
            'category' => $ride->category?->name,
            'vehicle_brand' => $ride->vehicleBrand?->name,
            'passenger_count' => $ride->passenger_count,
            'luggage_cabin' => $ride->luggage_cabin,
            'luggage_hold' => $ride->luggage_hold,
            'payment_channel' => $ride->payment_channel,
            'final_price' => (float) $ride->final_price,
            'driver_earnings' => (float) $ride->driver_earnings,
            'locked' => $this->resource['locked'],
            'unlocks_at' => $this->resource['unlocks_at']?->toIso8601String(),
            'can_claim' => $this->resource['can_claim'],
            'is_mad' => $this->resource['is_mad'] ?? false,
            'requested' => $this->resource['requested'] ?? false,
            'reasons' => $this->resource['reasons'],
        ];
    }
}
