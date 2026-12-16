<?php

namespace App\Http\Resources;

use App\Models\VtcRide;
use App\Support\VtcNavigationLinks;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Contact details are disclosed progressively (vtc_spec.md §5.8): the client
 * sees the driver, and the driver the client, only once details_sent_at is
 * stamped (T-24 h, or at assignment when later). Commission figures are
 * admin-only; a driver sees his own earnings.
 */
class VtcRideResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $viewer = $request->user('api');
        $isAdmin = (bool) $viewer?->isAdmin();
        $isDriver = $viewer && $this->driver && $this->driver->user_id === $viewer->id;
        $contactsOpen = $isAdmin || $this->details_sent_at !== null;

        return [
            'id' => $this->uuid,
            'booking_reference' => $this->booking_reference,
            'ride_type' => $this->ride_type,
            'status' => $this->status,
            'is_blocked' => $this->is_blocked,
            // Immediate rides: searching → offered → (published on the marketplace when nobody accepts).
            'dispatch_status' => $this->dispatch_status,
            'dispatch_attempts' => $this->dispatch_attempts,
            'published_to_marketplace_at' => $this->published_to_marketplace_at?->toIso8601String(),

            'category' => $this->whenLoaded('category', fn () => $this->category ? [
                'id' => $this->category->uuid,
                'code' => $this->category->code,
                'name' => $this->category->name,
            ] : null),
            'vehicle_brand' => $this->whenLoaded('vehicleBrand', fn () => $this->vehicleBrand?->name),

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
            'estimated_distance_km' => (float) $this->estimated_distance_km,
            'estimated_duration_min' => $this->estimated_duration_min,

            'scheduled_at' => $this->scheduled_at?->toIso8601String(),
            'requires_date_confirmation' => $this->requires_date_confirmation,
            'return_type' => $this->return_type,
            'return_scheduled_at' => $this->return_scheduled_at?->toIso8601String(),

            'passenger_count' => $this->passenger_count,
            'luggage_cabin' => $this->luggage_cabin,
            'luggage_hold' => $this->luggage_hold,
            'booking_for_other' => $this->booking_for_other,
            'passenger_name' => $this->when($contactsOpen || ! $isDriver, $this->passenger_name),
            'passenger_phone' => $this->when($contactsOpen || ! $isDriver, $this->passenger_phone),
            'customer_notes' => $this->customer_notes,

            'price' => [
                'fare' => (float) $this->fare,
                'brand_supplement' => (float) $this->brand_supplement,
                'discount_code' => $this->discount_code,
                'discount_amount' => (float) $this->discount_amount,
                'subtotal' => (float) $this->subtotal,
                'taxes' => (float) $this->taxes,
                'final_price' => (float) $this->final_price,
                'amount_paid' => (float) $this->amount_paid,
                'amount_due' => $this->amountDue(),
            ],
            'driver_earnings' => $this->when($isAdmin || $isDriver, fn () => (float) $this->driver_earnings),
            'platform_fee' => $this->when($isAdmin, fn () => (float) $this->platform_fee),

            'payment_channel' => $this->payment_channel,
            'payment_status' => $this->payment_status,

            'customer' => $this->whenLoaded('customer', fn () => $this->customer ? [
                'id' => $this->customer->uuid,
                'full_name' => $this->customer->full_name,
                'email' => $this->when($contactsOpen || ! $isDriver, $this->customer->email),
                'phone' => $this->when($contactsOpen || ! $isDriver, $this->customer->phone),
            ] : null),

            'driver' => $this->whenLoaded('driver', fn () => $this->driver ? [
                'id' => $this->driver->user?->uuid,
                'full_name' => $this->driver->user?->full_name,
                'phone' => $this->when($contactsOpen || $isDriver, $this->driver->user?->phone),
                'avatar_url' => $this->driver->user?->avatar_url,
            ] : null),
            'vehicle' => $this->whenLoaded('vehicle', fn () => $this->vehicle ? [
                'brand' => $this->vehicle->vehicleModel?->vehicleBrand?->name,
                'model' => $this->vehicle->vehicleModel?->name,
                'color' => $this->vehicle->color,
                'license_plate' => $this->when($contactsOpen || $isDriver, $this->vehicle->license_plate),
            ] : null),
            'contacts_available' => $contactsOpen,
            // Waze / Google Maps / Plans / Mappy hand-off, for the driver only while the ride is on.
            'navigation' => $this->when(
                $isDriver && in_array($this->status, [...VtcRide::DRIVER_ASSIGNED_STATUSES, 'in_progress'], true),
                fn () => VtcNavigationLinks::for($this->resource)
            ),

            'confirmed_at' => $this->confirmed_at?->toIso8601String(),
            'accepted_at' => $this->accepted_at?->toIso8601String(),
            'started_at' => $this->started_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $this->cancellation_reason,
            'cancellation_fee' => (float) $this->cancellation_fee,
            'arrived_at' => $this->arrived_at?->toIso8601String(),
            'cancellation_requested_at' => $this->cancellation_requested_at?->toIso8601String(),

            'admin_notes' => $this->when($isAdmin, $this->admin_notes),
            'dispatch_offers' => $this->when($isAdmin && $this->relationLoaded('dispatchOffers'), fn () => $this->dispatchOffers->map(fn ($o) => [
                'attempt' => $o->attempt,
                'driver' => $o->provider?->displayName(),
                'distance_km' => (float) $o->distance_km,
                'response' => $o->response ?? ($o->expires_at->isPast() ? 'expired' : 'pending'),
                'sent_at' => $o->created_at?->toIso8601String(),
            ])),
            'status_history' => $this->when($isAdmin && $this->relationLoaded('statusHistory'), fn () => $this->statusHistory->map(fn ($h) => [
                'from' => $h->from_status,
                'to' => $h->to_status,
                'by' => $h->changedBy?->full_name,
                'by_type' => $h->changed_by_type,
                'reason' => $h->reason,
                'at' => $h->created_at?->toIso8601String(),
            ])),

            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
