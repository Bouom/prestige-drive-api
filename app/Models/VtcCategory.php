<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class VtcCategory extends Model
{
    protected $fillable = [
        'uuid',
        'code',
        'name',
        'description',
        'max_passengers',
        'max_luggage',
        'image_url',
        'is_electric_only',
        'allows_brand_choice',
        'allows_mise_a_disposition',
        'is_popular',
        'is_active',
        'sort_order',
    ];

    // Mirrors the column default, so a freshly created model reports it too.
    protected $attributes = [
        'allows_brand_choice' => true,
    ];

    protected $casts = [
        'max_passengers' => 'integer',
        'max_luggage' => 'integer',
        'is_electric_only' => 'boolean',
        'allows_brand_choice' => 'boolean',
        'allows_mise_a_disposition' => 'boolean',
        'is_popular' => 'boolean',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($category) {
            if (empty($category->uuid)) {
                $category->uuid = (string) Str::uuid();
            }
        });
    }

    public function pricingRule(): HasOne
    {
        return $this->hasOne(VtcPricingRule::class);
    }

    public function brandSupplements(): HasMany
    {
        return $this->hasMany(VtcBrandSupplement::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered($query)
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }

    /**
     * Whether this category can carry the requested passengers and luggage.
     * Cabin and hold bags count together against max_luggage.
     */
    public function fits(int $passengers, int $luggage): bool
    {
        return $passengers <= $this->max_passengers && $luggage <= $this->max_luggage;
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
