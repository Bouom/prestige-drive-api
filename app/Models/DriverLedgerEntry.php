<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One movement on a driver's running account with LCP.
 *
 * `amount` is signed from the driver's point of view: positive means LCP
 * owes him, negative means he owes LCP. See DriverLedgerService for the
 * sign each type is recorded with.
 */
class DriverLedgerEntry extends Model
{
    use HasFactory;

    /**
     * Entries LCP generates itself when a ride reaches a given state.
     */
    public const AUTOMATIC_TYPES = [
        'payout_due',
        'cash_collected',
        'cheque_collected',
    ];

    /**
     * Entries an admin records after moving the money outside the app.
     */
    public const MANUAL_TYPES = [
        'payout_paid',
        'driver_refund',
        'driver_debit',
        'adjustment',
    ];

    protected $fillable = [
        'driver_profile_id',
        'ride_id',
        'service_line',
        'vtc_ride_id',
        'type',
        'amount',
        'currency',
        'status',
        'external_reference',
        'recorded_by',
        'occurred_at',
        'notes',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'occurred_at' => 'datetime',
    ];

    public function driverProfile(): BelongsTo
    {
        return $this->belongsTo(DriverProfile::class);
    }

    public function ride(): BelongsTo
    {
        return $this->belongsTo(Ride::class);
    }

    /**
     * Admin who recorded the movement (null for automatic entries).
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /**
     * Only entries that count towards the balance.
     */
    public function scopeConfirmed(Builder $query): Builder
    {
        return $query->where('status', 'confirmed');
    }

    /**
     * Entries the driver owes LCP.
     */
    public function scopeOwedToPlatform(Builder $query): Builder
    {
        return $query->where('amount', '<', 0);
    }

    /**
     * Entries LCP owes the driver.
     */
    public function scopeOwedToDriver(Builder $query): Builder
    {
        return $query->where('amount', '>', 0);
    }
}
