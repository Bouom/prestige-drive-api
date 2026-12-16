<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VtcMadDriverRequest extends Model
{
    protected $fillable = [
        'vtc_ride_id',
        'vtc_provider_profile_id',
        'message',
    ];

    protected $casts = [

    ];

    public function ride(): BelongsTo
    {
        return $this->belongsTo(VtcRide::class, 'vtc_ride_id');
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(VtcProviderProfile::class, 'vtc_provider_profile_id');
    }
}
