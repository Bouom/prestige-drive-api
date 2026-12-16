<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class VtcClientCharge extends Model
{
    protected $fillable = [
        'uuid',
        'vtc_ride_id',
        'user_id',
        'vtc_driver_claim_id',
        'reason',
        'description',
        'amount',
        'status',
        'payment_id',
        'failure_message',
        'processed_at',
        'processed_by',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'processed_at' => 'datetime',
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

    public const REASON_LABELS = [
        'cancellation_fee' => 'Frais d\'annulation',
        'no_show_fee' => 'Client absent',
        'claim' => 'Réclamation chauffeur',
        'other' => 'Autre',
    ];

    public function ride(): BelongsTo
    {
        return $this->belongsTo(VtcRide::class, 'vtc_ride_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function claim(): BelongsTo
    {
        return $this->belongsTo(VtcDriverClaim::class, 'vtc_driver_claim_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
