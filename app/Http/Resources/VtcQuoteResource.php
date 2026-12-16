<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class VtcQuoteResource extends JsonResource
{
    /** Pricing keys only an admin may see (commission split). */
    private const ADMIN_ONLY_PRICING_KEYS = ['platform_fee_rate', 'platform_fee_amount', 'driver_earnings', 'multiplier', 'rate_per_km'];

    public function toArray(Request $request): array
    {
        $isAdmin = (bool) $request->user('api')?->isAdmin();
        $strip = fn (?array $pricing) => $pricing === null || $isAdmin
            ? $pricing
            : array_diff_key($pricing, array_flip(self::ADMIN_ONLY_PRICING_KEYS));

        return [
            'id' => $this->uuid,
            'ride_type' => $this->ride_type,
            'email' => $this->email,
            'phone' => $this->phone,

            'pickup' => [
                'address' => $this->pickup_address,
                'latitude' => (float) $this->pickup_latitude,
                'longitude' => (float) $this->pickup_longitude,
            ],
            'dropoff' => [
                'address' => $this->dropoff_address,
                'latitude' => (float) $this->dropoff_latitude,
                'longitude' => (float) $this->dropoff_longitude,
            ],
            'stops' => collect($this->stops ?? [])->map(fn ($s) => ['address' => $s['address'], 'latitude' => (float) $s['latitude'], 'longitude' => (float) $s['longitude']])->values(),

            'scheduled_at' => $this->scheduled_at?->toIso8601String(),
            'requires_date_confirmation' => $this->requires_date_confirmation,
            'return_type' => $this->return_type,
            'return_scheduled_at' => $this->return_scheduled_at?->toIso8601String(),

            'passenger_count' => $this->passenger_count,
            'luggage_cabin' => $this->luggage_cabin,
            'luggage_hold' => $this->luggage_hold,
            'booking_for_other' => $this->booking_for_other,
            'passenger_name' => $this->passenger_name,
            'passenger_phone' => $this->passenger_phone,

            'estimated_distance_km' => (float) $this->estimated_distance_km,
            'estimated_duration_min' => $this->estimated_duration_min,
            'discount_code' => $this->discount_code,

            'prices' => collect($this->prices ?? [])->map($strip)->values(),

            'selection' => $this->selected_vtc_category_id ? [
                'category_id' => $this->selectedCategory?->uuid,
                'category_name' => $this->selectedCategory?->name,
                'vehicle_brand_id' => $this->selected_vehicle_brand_id,
                'vehicle_brand_name' => $this->selectedBrand?->name,
                'price' => (float) $this->selected_price,
                'pricing' => $strip($this->selected_pricing),
                'selected_at' => $this->selected_at?->toIso8601String(),
            ] : null,

            'accepts_marketing' => $this->accepts_marketing,
            'is_expired' => $this->isExpired(),
            'expires_at' => $this->expires_at?->toIso8601String(),
            'is_converted' => $this->converted_to_vtc_ride_id !== null,
            'created_at' => $this->created_at?->toIso8601String(),

            'user' => $this->when($isAdmin, fn () => $this->user ? [
                'id' => $this->user->uuid,
                'full_name' => $this->user->full_name,
                'email' => $this->user->email,
            ] : null),
            'ip_address' => $this->when($isAdmin, $this->ip_address),
        ];
    }
}
