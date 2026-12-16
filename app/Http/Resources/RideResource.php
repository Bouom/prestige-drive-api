<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RideResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isAssignedDriver = $this->isDriverViewer($request);
        $isAdmin = $this->isAdminViewer($request);
        $isCustomer = $request->user()?->id === $this->customer_id;
        $isFullAccess = $isAdmin || $isCustomer || $isAssignedDriver;

        return [
            'id' => $this->uuid,
            'booking_reference' => $this->booking_reference,
            'is_hidden_from_users' => (bool) $this->is_hidden_from_users,
            'can_claim' => $this->status === 'confirmed' && is_null($this->driver_id) && ! $this->is_hidden_from_users,

            // Customer (masked for drivers before claiming or being attributed)
            'customer' => $isFullAccess && $this->customer ? [
                'id' => $this->customer->uuid,
                'name' => $this->customer->full_name,
                'phone' => $this->customer->phone,
                'avatar' => $this->customer->avatar_url,
            ] : null,

            // Driver (if assigned)
            'driver' => $this->when($this->driver, function () {
                return [
                    'id' => $this->driver->user->uuid,
                    'name' => $this->driver->user->full_name,
                    'phone' => $this->driver->user->phone,
                    'avatar' => $this->driver->user->avatar_url,
                    'license_number' => $this->driver->license_number,
                    'rating' => (float) $this->driver->user->average_rating,
                    'company_name' => $this->driver->company?->trade_name ?? $this->driver->company?->legal_name,
                ];
            }),

            // The two companies a ride can involve, kept apart: the société
            // that booked it, and the one employing the driver.
            'companies' => [
                'booked_by' => $this->whenLoaded('company', fn () => $this->company ? [
                    'uuid' => $this->company->uuid,
                    'name' => $this->company->trade_name ?? $this->company->legal_name,
                ] : null),
                'driver_employer' => $this->whenLoaded('driverCompany', fn () => $this->driverCompany ? [
                    'uuid' => $this->driverCompany->uuid,
                    'name' => $this->driverCompany->trade_name ?? $this->driverCompany->legal_name,
                ] : null),
            ],

            // Vehicle (masked for drivers before claiming or being attributed)
            'vehicle' => $isFullAccess && $this->vehicle ? [
                'id' => $this->vehicle->uuid,
                'brand' => $this->vehicle->vehicleModel->vehicleBrand->name,
                'model' => $this->vehicle->vehicleModel->name,
                'license_plate' => $this->vehicle->license_plate,
                'color' => $this->vehicle->color,
                'year' => $this->vehicle->year,
            ] : null,

            // Trip Details
            'trip' => [
                'type' => [
                    'name' => $this->tripType->name,
                    'display_name' => $this->tripType->display_name,
                ],
                'pickup' => [
                    'address' => $this->pickup_address,
                    'coordinates' => [
                        'latitude' => (float) $this->pickup_latitude,
                        'longitude' => (float) $this->pickup_longitude,
                    ],
                ],
                'dropoff' => [
                    'address' => $this->dropoff_address,
                    'coordinates' => [
                        'latitude' => (float) $this->dropoff_latitude,
                        'longitude' => (float) $this->dropoff_longitude,
                    ],
                ],
                'waypoints' => RideWaypointResource::collection($this->whenLoaded('waypoints')),
            ],

            // Schedule & Timing
            'schedule' => [
                'scheduled_at' => $this->scheduled_at->toIso8601String(),
                'accepted_at' => $this->accepted_at?->toIso8601String(),
                'started_at' => $this->started_at?->toIso8601String(),
                'completed_at' => $this->completed_at?->toIso8601String(),
                'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            ],

            // Distance & Duration
            'metrics' => [
                'estimated_distance_km' => (float) $this->estimated_distance_km,
                'estimated_duration_min' => $this->estimated_duration_min,
                'actual_distance_km' => $this->when($this->actual_distance_km, (float) $this->actual_distance_km),
                'actual_duration_min' => $this->when($this->actual_duration_min, $this->actual_duration_min),
            ],

            // Passengers & Options
            'details' => [
                'passenger_count' => $this->passenger_count,
                'has_luggage' => $this->has_luggage,
                'requires_child_seat' => $this->requires_child_seat,
                'is_round_trip' => $this->is_round_trip,
                'return_scheduled_at' => $this->return_scheduled_at?->toIso8601String(),
            ],

            // Pricing (masked for drivers before claiming or being attributed)
            'pricing' => $isFullAccess ? [
                'base_price' => (float) $this->base_price,
                'return_fee' => $this->when($this->isAdminViewer($request), (float) $this->return_fee),
                'surcharge' => (float) $this->surcharge,
                'discount_amount' => (float) $this->discount_amount,
                'discount_code' => $this->discount_code,
                'total_price' => (float) $this->total_price,
                'platform_fee' => $this->when($this->isAdminViewer($request), (float) $this->platform_fee),
                'taxes' => (float) $this->taxes,
                'final_price' => (float) $this->final_price,
                'driver_earnings' => $this->when(
                    $this->driver_earnings && ($this->isAdminViewer($request) || $this->isDriverViewer($request)),
                    (float) $this->driver_earnings
                ),
                'driver_paid_at' => $this->driver_paid_at?->toIso8601String(),
                'payment_type' => $this->payment_type,
                'payment_channel' => $this->payment_channel,
                'advance_amount' => $this->when($this->advance_amount, (float) $this->advance_amount),
                'amount_paid' => (float) $this->amount_paid,
                'amount_due' => (float) max(0, $this->final_price - $this->amount_paid),
                'driver_collected_at' => $this->driver_collected_at?->toIso8601String(),
                'driver_collected_amount' => $this->when(
                    $this->driver_collected_amount,
                    (float) $this->driver_collected_amount
                ),
            ] : [
                'payment_type' => $this->payment_type,
                'payment_channel' => $this->payment_channel,
                'base_price' => 0.0,
                'total_price' => 0.0,
                'final_price' => 0.0,
                'amount_paid' => 0.0,
                'amount_due' => 0.0,
                'surcharge' => 0.0,
                'taxes' => 0.0,
                'discount_amount' => 0.0,
                'discount_code' => null,
                'driver_earnings' => null,
                'driver_paid_at' => null,
                'driver_collected_at' => null,
            ],

            // Status
            'status' => $this->status,
            'payment_status' => $this->payment_status,

            // Notes
            'notes' => $this->when($request->user(), [
                'customer_notes' => $this->customer_notes,
                'driver_notes' => $this->when($this->driver_notes && $request->user()?->isDriver(), $this->driver_notes),
                'admin_notes' => $this->when($this->admin_notes && $request->user()?->isAdmin(), $this->admin_notes),
                'cancellation_reason' => $this->cancellation_reason,
            ]),

            // Cancellation request (pending admin action)
            'cancellation_request' => $this->when($this->cancellation_requested_at, [
                'requested_at' => $this->cancellation_requested_at?->toIso8601String(),
                'reason' => $this->cancellation_reason,
            ]),

            // Media
            'photos' => [
                'pickup' => $this->pickup_photo_url,
                'dropoff' => $this->dropoff_photo_url,
            ],
            'media' => $this->when($this->relationLoaded('media'), function () {
                return [
                    'start' => MediaResource::collection($this->media->where('collection_name', 'ride_start')->values()),
                    'complete' => MediaResource::collection($this->media->where('collection_name', 'ride_complete')->values()),
                ];
            }),

            // Review
            'review' => ReviewResource::make($this->whenLoaded('review')),

            // Timestamps
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }

    /**
     * Whether the caller is an admin, who sees the internal breakdown.
     */
    private function isAdminViewer($request): bool
    {
        return $request->user()?->isAdmin() ?? false;
    }

    /**
     * Whether the caller is the driver assigned to this ride.
     *
     * Compares against the driver_id column rather than walking the driver
     * relation, so a collection of rides costs one profile lookup on the
     * caller instead of a query per row.
     */
    private function isDriverViewer($request): bool
    {
        $profileId = $request->user()?->driverProfile?->id;

        return $profileId !== null && $profileId === $this->driver_id;
    }
}
