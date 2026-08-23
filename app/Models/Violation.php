<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Violation extends Model
{
    use HasFactory, SoftDeletes;

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($violation) {
            if (empty($violation->uuid)) {
                $violation->uuid = (string) Str::uuid();
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    protected $fillable = [
        'uuid',
        'ride_id',
        'driver_id',
        'vehicle_id',
        'reported_by',
        'review_status',
        'verified_at',
        'verified_by',
        'forwarded_at',
        'rejection_reason',
        'violation_type',
        'violation_date',
        'location',
        'fine_amount',
        'currency',
        'responsible_party',
        'ticket_number',
        'ticket_document_url',
        'is_paid',
        'paid_at',
        'paid_by',
        'payment_method',
        'is_disputed',
        'dispute_reason',
        'dispute_status',
        'dispute_resolved_at',
        'admin_notes',
        'metadata',
    ];

    protected $casts = [
        'violation_date' => 'datetime',
        'verified_at' => 'datetime',
        'forwarded_at' => 'datetime',
        'fine_amount' => 'decimal:2',
        'is_paid' => 'boolean',
        'paid_at' => 'datetime',
        'is_disputed' => 'boolean',
        'dispute_resolved_at' => 'datetime',
        'metadata' => 'array',
    ];

    /**
     * Get the related ride.
     */
    public function ride(): BelongsTo
    {
        return $this->belongsTo(Ride::class);
    }

    /**
     * Get the driver.
     */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(DriverProfile::class, 'driver_id');
    }

    /**
     * Get the vehicle.
     */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    /**
     * Get the user who paid the fine.
     */
    public function paidBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    /**
     * Client (or admin) who submitted the PV.
     */
    public function reportedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    /**
     * Admin who checked the PV against the ride.
     */
    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    /**
     * Scanned ticket and any supporting images.
     */
    public function media(): MorphMany
    {
        return $this->morphMany(Media::class, 'mediable');
    }

    /**
     * Only PVs the admin has released to the driver. A driver must never
     * see a PV before it has been checked against his ride.
     */
    public function scopeVisibleToDriver($query)
    {
        return $query->whereNotNull('forwarded_at')
            ->where('review_status', 'forwarded');
    }

    /**
     * PVs still waiting for the admin to check them.
     */
    public function scopePendingReview($query)
    {
        return $query->where('review_status', 'submitted');
    }

    /**
     * Whether the ticket's timestamp falls inside the ride the client
     * attached it to. This is the check Thierry does by hand — the PV only
     * concerns LCP if our driver had the vehicle at that moment.
     */
    public function fallsWithinRide(): ?bool
    {
        $ride = $this->ride;

        if (! $ride || ! $ride->started_at || ! $this->violation_date) {
            return null;
        }

        $end = $ride->completed_at ?? now();

        return $this->violation_date->between($ride->started_at, $end);
    }

    /**
     * Scope to get unpaid violations.
     */
    public function scopeUnpaid($query)
    {
        return $query->where('is_paid', false);
    }

    /**
     * Scope to get disputed violations.
     */
    public function scopeDisputed($query)
    {
        return $query->where('is_disputed', true)
            ->where('dispute_status', 'pending');
    }
}
