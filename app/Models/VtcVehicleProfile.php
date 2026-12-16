<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class VtcVehicleProfile extends Model
{
    use SoftDeletes;

    public const BODY_TYPES = [
        'citadine' => 'Citadine',
        'break' => 'Combi / Break',
        'suv' => 'SUV / Pick-up',
        'berline' => 'Berline',
        'van' => 'Van',
        'autre' => 'Autre',
    ];

    protected $fillable = [
        'uuid',
        'vehicle_id',
        'vtc_provider_profile_id',
        'body_type',
        'first_registration_year',
        'insurance_valid_from',
        'insurance_valid_until',
        'status',
        'rejection_reason',
        'validated_at',
        'validated_by',
        'blocked_at',
        'block_reason',
        'block_source',
    ];

    protected $casts = [
        'first_registration_year' => 'integer',
        'insurance_valid_from' => 'date',
        'insurance_valid_until' => 'date',
        'validated_at' => 'datetime',
        'blocked_at' => 'datetime',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($profile) {
            if (empty($profile->uuid)) {
                $profile->uuid = (string) Str::uuid();
            }
        });
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(VtcProviderProfile::class, 'vtc_provider_profile_id');
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(VtcCategory::class, 'vtc_vehicle_categories')->withTimestamps();
    }

    /** Vehicle documents and the five mandatory photos. */
    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }

    public function validator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
