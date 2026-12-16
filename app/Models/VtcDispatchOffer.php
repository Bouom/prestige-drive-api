<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class VtcDispatchOffer extends Model
{
    protected $fillable = [
        'uuid',
        'vtc_ride_id',
        'vtc_provider_profile_id',
        'vtc_vehicle_profile_id',
        'attempt',
        'distance_km',
        'expires_at',
        'response',
        'responded_at',
    ];

    protected $casts = [
        'attempt' => 'integer',
        'distance_km' => 'decimal:2',
        'expires_at' => 'datetime',
        'responded_at' => 'datetime',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($offer) {
            if (empty($offer->uuid)) {
                $offer->uuid = (string) Str::uuid();
            }
        });
    }

    public function ride(): BelongsTo
    {
        return $this->belongsTo(VtcRide::class, 'vtc_ride_id');
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(VtcProviderProfile::class, 'vtc_provider_profile_id');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(VtcVehicleProfile::class, 'vtc_vehicle_profile_id');
    }

    public function isPending(): bool
    {
        return $this->response === null && $this->expires_at->isFuture();
    }

    public function scopePending($query)
    {
        return $query->whereNull('response');
    }
}
