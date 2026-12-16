<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class VtcMadRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isAdmin = (bool) $request->user('api')?->isAdmin();

        return [
            'id' => $this->uuid,
            'reference' => $this->reference,
            'status' => $this->status,
            'contact_name' => $this->contact_name,
            'email' => $this->email,
            'phone' => $this->phone,
            'category' => $this->category ? ['id' => $this->category->uuid, 'name' => $this->category->name] : null,
            'start_address' => $this->start_address,
            'start_latitude' => (float) $this->start_latitude,
            'start_longitude' => (float) $this->start_longitude,
            'start_at' => $this->start_at?->toIso8601String(),
            'end_at' => $this->end_at?->toIso8601String(),
            'passenger_count' => $this->passenger_count,
            'details' => $this->details,
            'stops' => $this->stops->map(fn ($s) => [
                'position' => $s->position,
                'address' => $s->address,
                'purpose' => $s->purpose,
                'duration_minutes' => $s->duration_minutes,
                'departure_at' => $s->departure_at?->toIso8601String(),
                'is_final' => $s->is_final,
            ])->values(),
            'quoted_price' => $this->quoted_price !== null ? (float) $this->quoted_price : null,
            'quote_message' => $this->quote_message,
            'quoted_at' => $this->quoted_at?->toIso8601String(),
            'quote_valid_until' => $this->quote_valid_until?->toIso8601String(),
            'decline_reason' => $this->decline_reason,
            'ride' => $this->ride ? ['id' => $this->ride->uuid, 'booking_reference' => $this->ride->booking_reference, 'status' => $this->ride->status] : null,
            'admin_notes' => $this->when($isAdmin, $this->admin_notes),
            'driver_requests' => $this->when($isAdmin && $this->ride, fn () => \App\Models\VtcMadDriverRequest::with('provider.driverProfile.user')
                ->where('vtc_ride_id', $this->ride->id)->get()->map(fn ($r) => [
                    'provider_id' => $r->provider?->uuid,
                    'name' => $r->provider?->displayName(),
                    'phone' => $r->provider?->driverProfile?->user?->phone,
                    'message' => $r->message,
                    'at' => $r->created_at?->toIso8601String(),
                ])),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
