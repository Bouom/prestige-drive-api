<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayoutBatchItem extends Model
{
    protected $fillable = [
        'payout_batch_id',
        'account_type',
        'driver_profile_id',
        'company_id',
        'name',
        'iban',
        'amount_lcp',
        'amount_vtc',
        'total',
        'breakdown',
        'status',
        'external_reference',
    ];

    protected $casts = [
        'amount_lcp' => 'decimal:2',
        'amount_vtc' => 'decimal:2',
        'total' => 'decimal:2',
        'breakdown' => 'array',
    ];

    public function batch(): BelongsTo
    {
        return $this->belongsTo(PayoutBatch::class, 'payout_batch_id');
    }

    public function driverProfile(): BelongsTo
    {
        return $this->belongsTo(DriverProfile::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
