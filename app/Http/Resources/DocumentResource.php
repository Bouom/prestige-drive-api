<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class DocumentResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array|\Illuminate\Contracts\Support\Arrayable|\JsonSerializable
     */
    public function toArray($request)
    {
        $expiresAt = $this->expires_at;
        $daysLeft = $expiresAt ? (int) now()->startOfDay()->diffInDays($expiresAt->copy()->startOfDay(), false) : null;

        return [
            'uuid' => $this->uuid,
            'document_type' => new DocumentTypeResource($this->whenLoaded('documentType')),
            'file_name' => $this->file_name,
            'file_url' => $this->file_path ? Storage::disk('public')->url($this->file_path) : null,
            'file_size' => $this->file_size,
            'mime_type' => $this->mime_type,
            'document_number' => $this->document_number,

            // The columns are issued_at / expires_at / status. The older keys below
            // are kept because the admin and company screens read them.
            'issued_at' => $this->issued_at?->toDateString(),
            'expires_at' => $expiresAt?->toDateString(),
            'status' => $this->status,
            'issue_date' => $this->issued_at?->toDateString(),
            'expiry_date' => $expiresAt?->toDateString(),
            'is_verified' => $this->status === 'approved',

            'verifier' => new UserResource($this->whenLoaded('verifiedBy')),
            'verified_at' => $this->verified_at?->toIso8601String(),
            'rejection_reason' => $this->rejection_reason,
            'verification_notes' => $this->rejection_reason,
            'is_expired' => $this->status === 'expired' || ($daysLeft !== null && $daysLeft < 0),
            'expires_soon' => $daysLeft !== null && $daysLeft >= 0 && $daysLeft <= 30,
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
