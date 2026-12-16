<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VtcMadStop extends Model
{
    protected $fillable = [
        'vtc_mad_request_id',
        'position',
        'address',
        'latitude',
        'longitude',
        'purpose',
        'duration_minutes',
        'departure_at',
        'is_final',
    ];

    protected $casts = [
        'latitude' => 'decimal:8',
        'longitude' => 'decimal:8',
        'position' => 'integer',
        'duration_minutes' => 'integer',
        'departure_at' => 'datetime',
        'is_final' => 'boolean',
    ];

    public function request(): BelongsTo
    {
        return $this->belongsTo(VtcMadRequest::class, 'vtc_mad_request_id');
    }
}
