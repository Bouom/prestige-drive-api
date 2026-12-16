<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Str;

class VtcDriverClaim extends Model
{
    protected $fillable = [
        'uuid',
        'vtc_ride_id',
        'vtc_provider_profile_id',
        'type',
        'description',
        'amount_claimed',
        'status',
        'amount_granted',
        'admin_response',
        'decided_by',
        'decided_at',
    ];

    protected $casts = [
        'amount_claimed' => 'decimal:2',
        'amount_granted' => 'decimal:2',
        'decided_at' => 'datetime',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            if (empty($model->uuid)) {
                $model->uuid = (string) Str::uuid();
            }
        });
    }

    public const TYPE_LABELS = [
        'unpaid_cash' => 'Espèces non réglées',
        'damage' => 'Dégradation du véhicule',
        'behaviour' => 'Mauvais comportement',
        'other' => 'Autre',
    ];

    public function ride(): BelongsTo
    {
        return $this->belongsTo(VtcRide::class, 'vtc_ride_id');
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(VtcProviderProfile::class, 'vtc_provider_profile_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** Photos (collection vtc_claim). */
    public function media(): MorphMany
    {
        return $this->morphMany(Media::class, 'mediable');
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
