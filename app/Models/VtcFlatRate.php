<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Forfait: a fixed client price (TTC) between two zones.
 */
class VtcFlatRate extends Model
{
    protected $fillable = [
        'uuid',
        'origin_zone_id',
        'destination_zone_id',
        'bidirectional',
        'price',
        'currency',
        'category_prices',
        'is_active',
        'notes',
    ];

    protected $casts = [
        'bidirectional' => 'boolean',
        'price' => 'decimal:2',
        'category_prices' => 'array',
        'is_active' => 'boolean',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($rate) {
            if (empty($rate->uuid)) {
                $rate->uuid = (string) Str::uuid();
            }
        });
    }

    public function origin(): BelongsTo
    {
        return $this->belongsTo(VtcZone::class, 'origin_zone_id');
    }

    public function destination(): BelongsTo
    {
        return $this->belongsTo(VtcZone::class, 'destination_zone_id');
    }

    /**
     * One-way TTC price for a category: its own price when the admin set
     * one, otherwise the base price × the category multiplier.
     */
    public function priceFor(VtcCategory $category): float
    {
        $own = $this->category_prices[$category->code] ?? null;
        if ($own !== null && $own !== '') {
            return (float) $own;
        }

        return round((float) $this->price * (float) ($category->pricingRule?->multiplier ?? 1), 2);
    }

    public function label(): string
    {
        return ($this->origin?->name ?? '?').($this->bidirectional ? ' ↔ ' : ' → ').($this->destination?->name ?? '?');
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
