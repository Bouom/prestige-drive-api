<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class VtcProviderProfile extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'uuid',
        'provider_type',
        'driver_profile_id',
        'company_id',
        'status',
        'legal_name',
        'initials',
        'legal_form',
        'siret',
        'rcs_number',
        'rcs_city',
        'business_address',
        'business_postal_code',
        'business_city',
        'business_phone',
        'activity_departments',
        'selected_vtc_vehicle_profile_id',
        'is_online',
        'online_at',
        'current_latitude',
        'current_longitude',
        'location_updated_at',
        'terms_accepted_at',
        'submitted_at',
        'reviewed_at',
        'reviewed_by',
        'activated_at',
        'rejection_reason',
        'blocked_at',
        'block_reason',
        'block_source',
    ];

    protected $casts = [
        'activity_departments' => 'array',
        'is_online' => 'boolean',
        'online_at' => 'datetime',
        'current_latitude' => 'decimal:8',
        'current_longitude' => 'decimal:8',
        'location_updated_at' => 'datetime',
        'terms_accepted_at' => 'datetime',
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'activated_at' => 'datetime',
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

    public function driverProfile(): BelongsTo
    {
        return $this->belongsTo(DriverProfile::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(VtcCategory::class, 'vtc_provider_categories')->withTimestamps();
    }

    public function associates(): HasMany
    {
        return $this->hasMany(VtcCompanyAssociate::class);
    }

    public function vehicles(): HasMany
    {
        return $this->hasMany(VtcVehicleProfile::class);
    }

    /** Statut documents (KBIS, justificatif, RC pro…). */
    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }

    /** The vehicle chosen for the current working session. */
    public function selectedVehicle(): BelongsTo
    {
        return $this->belongsTo(VtcVehicleProfile::class, 'selected_vtc_vehicle_profile_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * Enrolment of the société a company_driver works for.
     */
    public function companyProvider(): ?self
    {
        if ($this->provider_type !== 'company_driver' || ! $this->company_id) {
            return null;
        }

        return self::where('provider_type', 'company')->where('company_id', $this->company_id)->first();
    }

    public function hasStatut(): bool
    {
        return in_array($this->provider_type, ['independent', 'company'], true);
    }

    public function hasDriverDocuments(): bool
    {
        return in_array($this->provider_type, ['independent', 'company_driver'], true);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /** Display name: the société, or the driver. */
    public function displayName(): string
    {
        return $this->provider_type === 'company'
            ? ($this->legal_name ?: $this->company?->legal_name ?? '—')
            : ($this->driverProfile?->user?->full_name ?? '—');
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
