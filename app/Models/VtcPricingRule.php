<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pricing of one VTC category. Null columns follow the platform value — see
 * the effective*() accessors, which are the only place the fallbacks live.
 */
class VtcPricingRule extends Model
{
    protected $fillable = [
        'vtc_category_id',
        'multiplier',
        'base_fee',
        'rate_per_km',
        'minimum_fare',
        'included_minutes',
        'rate_per_extra_minute',
        'commission_rate',
        'updated_by',
    ];

    protected $casts = [
        'multiplier' => 'decimal:2',
        'base_fee' => 'decimal:2',
        'rate_per_km' => 'decimal:2',
        'minimum_fare' => 'decimal:2',
        'included_minutes' => 'integer',
        'rate_per_extra_minute' => 'decimal:2',
        'commission_rate' => 'decimal:2',
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(VtcCategory::class, 'vtc_category_id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Null rate means "follow the active LCP Prix rate", so an admin changing
     * Prix moves VTC prices with it until a category gets its own rate.
     */
    public function effectiveRatePerKm(): float
    {
        return $this->rate_per_km !== null ? (float) $this->rate_per_km : Prix::getActiveRate();
    }

    public function effectiveMinimumFare(): float
    {
        return $this->minimum_fare !== null
            ? (float) $this->minimum_fare
            : (float) config('lcp.ride.minimum_fare', 10.00);
    }

    public function effectiveIncludedMinutes(): int
    {
        return $this->included_minutes ?? (int) config('lcp.vtc.included_minutes', 60);
    }

    public function effectiveRatePerExtraMinute(): float
    {
        return $this->rate_per_extra_minute !== null
            ? (float) $this->rate_per_extra_minute
            : (float) config('lcp.vtc.rate_per_extra_minute', 0.03);
    }

    public function effectiveCommissionRate(): float
    {
        return $this->commission_rate !== null
            ? (float) $this->commission_rate
            : (float) config('lcp.ride.commission_rate', 33.33);
    }
}
