<?php

namespace App\Models;

use App\Support\FrenchDepartments;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A pricing zone: a list of postal codes, or a point and a radius.
 */
class VtcZone extends Model
{
    protected $fillable = [
        'uuid',
        'name',
        'country_code',
        'kind',
        'postal_codes',
        'address',
        'center_latitude',
        'center_longitude',
        'radius_km',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'postal_codes' => 'array',
        'center_latitude' => 'decimal:8',
        'center_longitude' => 'decimal:8',
        'radius_km' => 'decimal:2',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($zone) {
            if (empty($zone->uuid)) {
                $zone->uuid = (string) Str::uuid();
            }
        });
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * @param  string|null  $postalCode  the point's postal code, when known
     */
    public function contains(float $latitude, float $longitude, ?string $postalCode): bool
    {
        if ($this->kind === 'radius') {
            return $this->center_latitude !== null && $this->radius_km !== null
                && FrenchDepartments::haversine($latitude, $longitude, (float) $this->center_latitude, (float) $this->center_longitude)
                    <= (float) $this->radius_km;
        }

        return $postalCode !== null
            && in_array(self::normalize($postalCode), array_map([self::class, 'normalize'], $this->postal_codes ?? []), true);
    }

    public static function normalize(string $postalCode): string
    {
        return strtoupper(preg_replace('/\s+/', '', $postalCode));
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
