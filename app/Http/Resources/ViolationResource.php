<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class ViolationResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * The time-window check and the admin notes are admin-only: they are
     * the reasoning behind the decision, not something the client or the
     * driver needs to see.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function toArray($request)
    {
        $isAdmin = $request->user()?->isAdmin() ?? false;

        return [
            'uuid' => $this->uuid,
            'ticket_number' => $this->ticket_number,
            'violation_type' => $this->violation_type,
            'violation_date' => $this->violation_date?->toIso8601String(),
            'location' => $this->location,
            'fine_amount' => (float) $this->fine_amount,
            'currency' => $this->currency,
            'responsible_party' => $this->responsible_party,
            'review_status' => $this->review_status,
            'document_url' => $this->ticket_document_url,

            'is_paid' => (bool) $this->is_paid,
            'paid_at' => $this->paid_at?->toIso8601String(),

            'ride' => $this->whenLoaded('ride', fn () => [
                'uuid' => $this->ride->uuid,
                'booking_reference' => $this->ride->booking_reference,
                'pickup_address' => $this->ride->pickup_address,
                'dropoff_address' => $this->ride->dropoff_address,
                'started_at' => $this->ride->started_at?->toIso8601String(),
                'completed_at' => $this->ride->completed_at?->toIso8601String(),
            ]),

            'driver' => $this->whenLoaded('driver', fn () => [
                'uuid' => $this->driver?->user?->uuid,
                'full_name' => $this->driver?->user?->full_name,
            ]),

            // The verification evidence: did the ticket's timestamp fall
            // inside the ride? null when the ride was never started.
            'falls_within_ride' => $this->when($isAdmin, fn () => $this->fallsWithinRide()),
            'admin_notes' => $this->when($isAdmin, $this->admin_notes),
            'rejection_reason' => $this->rejection_reason,

            'reported_by' => $this->whenLoaded('reportedBy', fn () => [
                'uuid' => $this->reportedBy?->uuid,
                'full_name' => $this->reportedBy?->full_name,
            ]),

            'verified_at' => $this->verified_at?->toIso8601String(),
            'forwarded_at' => $this->forwarded_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),

            'media' => MediaResource::collection($this->whenLoaded('media')),
        ];
    }
}
