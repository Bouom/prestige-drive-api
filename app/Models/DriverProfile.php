<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class DriverProfile extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'user_id',
        'company_id',
        'vehicle_id',
        'license_type_id',
        'license_number',
        'license_issued_at',
        'license_expires_at',
        'professional_card_number',
        'years_experience',
        'employment_type',
        'joined_platform_at',
        'is_available',
        'is_on_ride',
        'accepts_shared_rides',
        'max_passengers',
        'current_latitude',
        'current_longitude',
        'location_updated_at',
        'heading',
        'total_rides',
        'completed_rides',
        'cancelled_rides',
        'acceptance_rate',
        'cancellation_rate',
        'average_response_time',
        'total_earnings',
        'pending_payout',
        'is_verified',
        'verified_at',
        'verified_by',
        'iban',
        'bic',
        'bank_account_holder',
        'bio',
        'languages',
        'metadata',
        'blocked_at',
        'block_reason',
        'block_source',
    ];

    protected $casts = [
        'license_issued_at' => 'date',
        'license_expires_at' => 'date',
        'joined_platform_at' => 'date',
        'is_available' => 'boolean',
        'is_on_ride' => 'boolean',
        'accepts_shared_rides' => 'boolean',
        'current_latitude' => 'decimal:8',
        'current_longitude' => 'decimal:8',
        'location_updated_at' => 'datetime',
        'acceptance_rate' => 'decimal:2',
        'cancellation_rate' => 'decimal:2',
        'total_earnings' => 'decimal:2',
        'pending_payout' => 'decimal:2',
        'is_verified' => 'boolean',
        'verified_at' => 'datetime',
        'languages' => 'array',
        'metadata' => 'array',
        'blocked_at' => 'datetime',
    ];

    /**
     * Get the user associated with this driver profile.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the company this driver belongs to.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Get the currently assigned vehicle.
     */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    /**
     * Get the license type.
     */
    public function licenseType(): BelongsTo
    {
        return $this->belongsTo(LicenseType::class);
    }

    /**
     * Get the verifier (admin user).
     */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    /**
     * Get all rides assigned to this driver.
     */
    public function rides(): HasMany
    {
        return $this->hasMany(Ride::class, 'driver_id');
    }

    /**
     * Get all payouts for this driver.
     */
    public function payouts(): HasMany
    {
        return $this->hasMany(DriverPayout::class);
    }

    /**
     * Get all violations.
     */
    public function violations(): HasMany
    {
        return $this->hasMany(Violation::class, 'driver_id');
    }

    /**
     * Whether LCP settles this driver's balance with his company rather
     * than with him.
     *
     * Driven by `employment_type`, not by `company_id`: an independent
     * driver may be affiliated to a company and still be paid and debited
     * personally. A company_employed driver with no company on file falls
     * back to personal settlement — otherwise the balance would have no
     * account to settle against.
     */
    public function settlesWithCompany(): bool
    {
        return $this->employment_type === 'company_employed' && $this->company_id !== null;
    }

    /**
     * Who actually settles this driver's ledger balance: himself, or his
     * company. Same shape wherever the balance is shown — admin list,
     * admin detail, and the driver's own "Mon solde".
     *
     * @return array{type: 'driver'|'company', uuid: string, name: string}
     */
    public function settlementAccount(): array
    {
        return $this->settlesWithCompany()
            ? ['type' => 'company', 'uuid' => $this->company->uuid, 'name' => $this->company->legal_name]
            : ['type' => 'driver', 'uuid' => $this->user->uuid, 'name' => $this->user->full_name];
    }

    /**
     * Movements on this driver's running account with LCP.
     *
     * Sum of the confirmed entries is the balance: positive means LCP owes
     * him, negative means he owes LCP. Use DriverLedgerService to write.
     */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(DriverLedgerEntry::class);
    }

    /**
     * Get documents (polymorphic).
     */
    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }

    /**
     * Get rating (polymorphic).
     */
    public function rating(): MorphMany
    {
        return $this->morphMany(Rating::class, 'rateable');
    }

    /**
     * Scope to get only available drivers.
     */
    public function scopeAvailable($query)
    {
        return $query->where('is_available', true)
            ->where('is_on_ride', false)
            ->where('is_verified', true);
    }

    /**
     * Scope to get drivers near a location.
     */
    public function scopeNearby($query, $latitude, $longitude, $radiusKm = 10)
    {
        return $query->selectRaw('*, (6371 * ACOS(COS(RADIANS(?)) * COS(RADIANS(current_latitude)) * COS(RADIANS(current_longitude) - RADIANS(?)) + SIN(RADIANS(?)) * SIN(RADIANS(current_latitude)))) AS distance', [$latitude, $longitude, $latitude])
            ->having('distance', '<=', $radiusKm)
            ->orderBy('distance');
    }

    /**
     * Blocked for an expired document or by an admin — himself, or the
     * société employing him (a blocked company's documents stop its drivers).
     */
    public function isBlocked(): bool
    {
        if ($this->blocked_at !== null) {
            return true;
        }

        return $this->employment_type === 'company_employed'
            && $this->company_id
            && $this->company?->blocked_at !== null;
    }

    /**
     * Drivers who may be offered or assigned rides: not blocked themselves,
     * and not employed by a blocked société.
     */
    public function scopeOperational($query)
    {
        return $query->whereNull('driver_profiles.blocked_at')
            ->where(fn ($q) => $q->where('employment_type', '!=', 'company_employed')
                ->orWhereNull('driver_profiles.company_id')
                ->orWhereHas('company', fn ($c) => $c->whereNull('blocked_at')));
    }
}
