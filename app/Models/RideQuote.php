<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RideQuote extends Model
{
    use HasFactory;

    const UPDATED_AT = null;

    protected $fillable = [
        'user_id',
        'created_by_admin_id',
        'pickup_address',
        'pickup_latitude',
        'pickup_longitude',
        'dropoff_address',
        'dropoff_latitude',
        'dropoff_longitude',
        'trip_type_id',
        'trip_purpose',
        'is_round_trip',
        'passenger_count',
        'vehicle_brand_id',
        'vehicle_model_id',
        'scheduled_at',
        'return_scheduled_at',
        'estimated_distance_km',
        'estimated_duration_min',
        'estimated_price',
        'rate_per_km',
        'return_fee',
        'discount_code',
        'discount_amount',
        'discount_authorized_by',
        'pricing_breakdown',
        'customer_type',
        'converted_to_ride_id',
        'session_id',
        'guest_token',
        'guest_email',
        'ip_address',
        'expires_at',
    ];

    protected $casts = [
        'pickup_latitude' => 'decimal:8',
        'pickup_longitude' => 'decimal:8',
        'dropoff_latitude' => 'decimal:8',
        'dropoff_longitude' => 'decimal:8',
        'is_round_trip' => 'boolean',
        'scheduled_at' => 'datetime',
        'return_scheduled_at' => 'datetime',
        'estimated_distance_km' => 'decimal:2',
        'estimated_price' => 'decimal:2',
        'rate_per_km' => 'decimal:2',
        'return_fee' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'pricing_breakdown' => 'array',
        'expires_at' => 'datetime',
    ];

    /**
     * Get the user.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the admin who created this quote (if created by admin).
     */
    public function createdByAdmin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_admin_id');
    }

    /**
     * Get the trip type.
     */
    public function tripType(): BelongsTo
    {
        return $this->belongsTo(TripType::class);
    }

    public function vehicleBrand(): BelongsTo
    {
        return $this->belongsTo(VehicleBrand::class);
    }

    public function vehicleModel(): BelongsTo
    {
        return $this->belongsTo(VehicleModel::class);
    }

    /**
     * Get the converted ride.
     */
    public function convertedToRide(): BelongsTo
    {
        return $this->belongsTo(Ride::class, 'converted_to_ride_id');
    }

    /**
     * Scope to get unexpired quotes.
     */
    public function scopeValid($query)
    {
        return $query->where('expires_at', '>', now());
    }

    /**
     * Scope to get converted quotes.
     */
    public function scopeConverted($query)
    {
        return $query->whereNotNull('converted_to_ride_id');
    }

    /**
     * Scope to get quotes by guest token.
     */
    public function scopeForGuest($query, string $guestToken)
    {
        return $query->where('guest_token', $guestToken);
    }

    /**
     * Format duration in minutes into French hours and minutes.
     */
    public static function formatDuration(?int $minutes): string
    {
        return Ride::formatDuration($minutes);
    }

    public function getFormattedDurationAttribute(): string
    {
        return self::formatDuration($this->estimated_duration_min);
    }
}
