<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class VtcQuote extends Model
{
    protected $fillable = [
        'uuid',
        'user_id',
        'email',
        'phone',
        'ride_type',
        'pickup_address',
        'pickup_latitude',
        'pickup_longitude',
        'dropoff_address',
        'dropoff_latitude',
        'dropoff_longitude',
        'stops',
        'scheduled_at',
        'requires_date_confirmation',
        'return_type',
        'return_scheduled_at',
        'passenger_count',
        'luggage_cabin',
        'luggage_hold',
        'booking_for_other',
        'passenger_name',
        'passenger_phone',
        'estimated_distance_km',
        'estimated_duration_min',
        'discount_code',
        'customer_type',
        'prices',
        'selected_vtc_category_id',
        'selected_vehicle_brand_id',
        'selected_pricing',
        'selected_price',
        'selected_at',
        'accepts_marketing',
        'converted_to_vtc_ride_id',
        'ip_address',
        'expires_at',
    ];

    protected $casts = [
        'stops' => 'array',
        'pickup_latitude' => 'decimal:8',
        'pickup_longitude' => 'decimal:8',
        'dropoff_latitude' => 'decimal:8',
        'dropoff_longitude' => 'decimal:8',
        'scheduled_at' => 'datetime',
        'return_scheduled_at' => 'datetime',
        'requires_date_confirmation' => 'boolean',
        'passenger_count' => 'integer',
        'luggage_cabin' => 'integer',
        'luggage_hold' => 'integer',
        'booking_for_other' => 'boolean',
        'estimated_distance_km' => 'decimal:2',
        'estimated_duration_min' => 'integer',
        'prices' => 'array',
        'selected_pricing' => 'array',
        'selected_price' => 'decimal:2',
        'selected_at' => 'datetime',
        'accepts_marketing' => 'boolean',
        'expires_at' => 'datetime',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($quote) {
            if (empty($quote->uuid)) {
                $quote->uuid = (string) Str::uuid();
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function selectedCategory(): BelongsTo
    {
        return $this->belongsTo(VtcCategory::class, 'selected_vtc_category_id');
    }

    public function selectedBrand(): BelongsTo
    {
        return $this->belongsTo(VehicleBrand::class, 'selected_vehicle_brand_id');
    }

    public function ride(): BelongsTo
    {
        return $this->belongsTo(VtcRide::class, 'converted_to_vtc_ride_id');
    }

    /**
     * The trip as VtcPricingService prices it — the same shape at
     * simulation, selection and booking, so the price can be re-derived.
     */
    public function pricingTrip(): array
    {
        return [
            'distance_km' => (float) $this->estimated_distance_km,
            'duration_minutes' => $this->estimated_duration_min,
            'legs' => $this->isRoundTrip() ? 2 : 1,
            'is_round_trip' => $this->isRoundTrip(),
            'pickup' => ['latitude' => (float) $this->pickup_latitude, 'longitude' => (float) $this->pickup_longitude, 'address' => $this->pickup_address],
            'dropoff' => ['latitude' => (float) $this->dropoff_latitude, 'longitude' => (float) $this->dropoff_longitude, 'address' => $this->dropoff_address],
            'stops' => $this->stops ?? [],
            'scheduled_at' => $this->scheduled_at,
        ];
    }

    public function isRoundTrip(): bool
    {
        return $this->return_type !== 'none';
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function totalLuggage(): int
    {
        return $this->luggage_cabin + $this->luggage_hold;
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
