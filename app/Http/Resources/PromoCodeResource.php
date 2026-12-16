<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PromoCodeResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'description' => $this->description,
            'discount_type' => $this->discount_type,
            'discount_value' => (float) $this->discount_value,
            'target_type' => $this->target_type,
            'service_scope' => $this->service_scope ?? 'lcp',
            'starts_at' => $this->starts_at?->toIso8601String(),
            'max_uses' => $this->max_uses,
            'used_count' => $this->used_count,
            'is_active' => $this->is_active,
            'expires_at' => $this->expires_at?->toIso8601String(),
            'is_valid' => $this->isValid(),
            'created_by' => $this->whenLoaded('creator', function () {
                // User has no `name` attribute, only `full_name` — this read
                // `->name` before, which is always null.
                return [
                    'id' => $this->creator->id,
                    'name' => $this->creator->full_name,
                    'email' => $this->creator->email,
                ];
            }),
            // The one client this code is reserved for — null means anyone
            // matching target_type may use it. See PromoCode::isApplicableTo().
            'user' => $this->whenLoaded('user', fn () => $this->user ? [
                'uuid' => $this->user->uuid,
                'full_name' => $this->user->full_name,
                'email' => $this->user->email,
            ] : null),
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
