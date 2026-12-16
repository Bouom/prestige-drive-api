<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PromoCode extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'description',
        'discount_type',
        'discount_value',
        'target_type',
        'service_scope',
        'user_id',
        'starts_at',
        'max_uses',
        'used_count',
        'is_active',
        'expires_at',
        'created_by',
    ];

    protected $casts = [
        'discount_value' => 'decimal:2',
        'max_uses' => 'integer',
        'used_count' => 'integer',
        'is_active' => 'boolean',
        'starts_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Client this code was created for. Null means anyone matching
     * `target_type` may use it.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isValid(): bool
    {
        return $this->is_active
            && ($this->starts_at === null || $this->starts_at->isPast() || $this->starts_at->isCurrentMinute())
            && ($this->expires_at === null || $this->expires_at->isFuture())
            && ($this->max_uses === null || $this->used_count < $this->max_uses);
    }

    /**
     * @param  string  $service  'lcp' (driver-only module, the default for every
     *                           existing caller) or 'vtc'
     */
    public function isApplicableTo(?User $user = null, ?string $customerType = null, string $service = 'lcp'): bool
    {
        if (! $this->isValid()) {
            return false;
        }

        // Codes created before the VTC module have no scope and stay LCP-only.
        $scope = $this->service_scope ?? 'lcp';
        if ($scope !== 'all' && $scope !== $service) {
            return false;
        }

        // A personalised code belongs to one client and to nobody else.
        if ($this->user_id !== null) {
            return $user !== null && $user->id === $this->user_id;
        }

        $target = $this->target_type;
        if ($target === 'corporate') {
            $target = 'company';
        }

        if ($target === 'all') {
            return true;
        }

        if ($customerType) {
            $normalizedCustomerType = $customerType === 'corporate' ? 'company' : $customerType;

            return $normalizedCustomerType === $target;
        }

        if (! $user) {
            return false;
        }

        $userType = $user->userType->name ?? null;

        if ($target === 'company') {
            return $userType === 'company';
        }

        if ($target === 'individual') {
            return $userType === 'client';
        }

        return false;
    }

    public function incrementUsage(): void
    {
        $this->increment('used_count');
    }

    public function getRouteKeyName(): string
    {
        return 'code';
    }
}
