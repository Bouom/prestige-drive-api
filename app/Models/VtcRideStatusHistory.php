<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VtcRideStatusHistory extends Model
{
    protected $table = 'vtc_ride_status_history';

    const UPDATED_AT = null;

    protected $fillable = [
        'vtc_ride_id',
        'from_status',
        'to_status',
        'changed_by',
        'changed_by_type',
        'reason',
        'ip_address',
        'user_agent',
    ];

    public function ride(): BelongsTo
    {
        return $this->belongsTo(VtcRide::class, 'vtc_ride_id');
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
