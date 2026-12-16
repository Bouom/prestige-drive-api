<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class DriverLedgerEntryResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * `amount` keeps its sign: positive means LCP owes the driver, negative
     * means the driver owes LCP. `direction` spells that out for the UI.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'service_line' => $this->service_line,
            'amount' => (float) $this->amount,
            'direction' => (float) $this->amount >= 0 ? 'to_driver' : 'to_platform',
            'currency' => $this->currency,
            'status' => $this->status,
            'external_reference' => $this->external_reference,
            'notes' => $this->notes,
            'occurred_at' => $this->occurred_at?->toIso8601String(),
            'ride' => $this->whenLoaded('ride', fn () => [
                'uuid' => $this->ride->uuid,
                'booking_reference' => $this->ride->booking_reference,
                'final_price' => (float) $this->ride->final_price,
                'completed_at' => $this->ride->completed_at?->toIso8601String(),
            ]),
            'recorded_by' => $this->whenLoaded('recordedBy', fn () => [
                'uuid' => $this->recordedBy->uuid,
                'full_name' => $this->recordedBy->full_name,
            ]),
            // Only set for the cross-driver transaction log — a single
            // driver's own ledger (GET .../driver-ledger/{uuid}) already
            // gives his identity once, in the parent response.
            'driver' => $this->whenLoaded('driverProfile', fn () => [
                'uuid' => $this->driverProfile->user->uuid,
                'full_name' => $this->driverProfile->user->full_name,
                'settles_with' => $this->driverProfile->settlementAccount(),
            ]),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
