<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class VtcRide extends Model
{
    use SoftDeletes;

    /** Statuses before the driver starts the ride. */
    public const PRE_START_STATUSES = ['pending_payment', 'awaiting_driver', 'on_hold', 'assigned', 'driver_en_route', 'arrived'];

    /** Booked and still to happen (shown under "Prochaines courses"). */
    public const UPCOMING_STATUSES = ['awaiting_driver', 'on_hold', 'assigned', 'driver_en_route', 'arrived', 'in_progress'];

    /** A driver is attached and the ride has not started. */
    public const DRIVER_ASSIGNED_STATUSES = ['assigned', 'driver_en_route', 'arrived'];

    public const CANCELLED_STATUSES = ['cancelled_by_client', 'cancelled_by_driver', 'cancelled_by_admin', 'no_show'];

    public const FINISHED_STATUSES = ['completed', 'cancelled_by_client', 'cancelled_by_driver', 'cancelled_by_admin', 'no_show'];

    protected $fillable = [
        'uuid',
        'booking_reference',
        'vtc_quote_id',
        'vtc_mad_request_id',
        'customer_id',
        'company_id',
        'driver_id',
        'driver_company_id',
        'vehicle_id',
        'ride_type',
        'vtc_category_id',
        'vehicle_brand_id',
        'pickup_address',
        'pickup_latitude',
        'pickup_longitude',
        'dropoff_address',
        'dropoff_latitude',
        'dropoff_longitude',
        'stops',
        'estimated_distance_km',
        'estimated_duration_min',
        'scheduled_at',
        'requires_date_confirmation',
        'return_type',
        'return_scheduled_at',
        'passenger_count',
        'luggage_cabin',
        'luggage_hold',
        'booking_for_other',
        'passenger_name',
        'passenger_phone',
        'customer_notes',
        'fare',
        'brand_supplement',
        'discount_code',
        'discount_amount',
        'subtotal',
        'taxes',
        'final_price',
        'platform_fee',
        'driver_earnings',
        'pricing',
        'payment_channel',
        'payment_status',
        'amount_paid',
        'status',
        'is_blocked',
        'confirmed_at',
        'accepted_at',
        'started_at',
        'completed_at',
        'cancelled_at',
        'cancellation_reason',
        'cancellation_requested_at',
        'cancellation_requested_by',
        'details_sent_at',
        'reminder_sent_at',
        'no_driver_alert_sent_at',
        'terms_accepted_at',
        'accepts_marketing',
        'admin_notes',
        'start_comment',
        'dispatch_status',
        'dispatch_attempts',
        'dispatch_started_at',
        'published_to_marketplace_at',
        'arrived_at',
        'cancellation_fee',
        'end_comment',
        'assigned_by',
    ];

    protected $casts = [
        'stops' => 'array',
        'pickup_latitude' => 'decimal:8',
        'pickup_longitude' => 'decimal:8',
        'dropoff_latitude' => 'decimal:8',
        'dropoff_longitude' => 'decimal:8',
        'estimated_distance_km' => 'decimal:2',
        'estimated_duration_min' => 'integer',
        'scheduled_at' => 'datetime',
        'return_scheduled_at' => 'datetime',
        'requires_date_confirmation' => 'boolean',
        'passenger_count' => 'integer',
        'luggage_cabin' => 'integer',
        'luggage_hold' => 'integer',
        'booking_for_other' => 'boolean',
        'fare' => 'decimal:2',
        'brand_supplement' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'taxes' => 'decimal:2',
        'final_price' => 'decimal:2',
        'platform_fee' => 'decimal:2',
        'driver_earnings' => 'decimal:2',
        'pricing' => 'array',
        'amount_paid' => 'decimal:2',
        'is_blocked' => 'boolean',
        'dispatch_attempts' => 'integer',
        'dispatch_started_at' => 'datetime',
        'published_to_marketplace_at' => 'datetime',
        'arrived_at' => 'datetime',
        'cancellation_fee' => 'decimal:2',
        'confirmed_at' => 'datetime',
        'accepted_at' => 'datetime',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'cancellation_requested_at' => 'datetime',
        'details_sent_at' => 'datetime',
        'reminder_sent_at' => 'datetime',
        'no_driver_alert_sent_at' => 'datetime',
        'terms_accepted_at' => 'datetime',
        'accepts_marketing' => 'boolean',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($ride) {
            if (empty($ride->uuid)) {
                $ride->uuid = (string) Str::uuid();
            }
            if (empty($ride->booking_reference)) {
                $ride->booking_reference = static::newReference();
            }
        });
    }

    /**
     * VTC-YYYYMMDD-XXXXX. Unique, so a ride can always be traced back.
     */
    public static function newReference(): string
    {
        do {
            $reference = 'VTC-'.now()->format('Ymd').'-'.strtoupper(Str::random(5));
        } while (static::withTrashed()->where('booking_reference', $reference)->exists());

        return $reference;
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(DriverProfile::class, 'driver_id');
    }

    public function driverCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'driver_company_id');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(VtcCategory::class, 'vtc_category_id');
    }

    public function vehicleBrand(): BelongsTo
    {
        return $this->belongsTo(VehicleBrand::class);
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(VtcQuote::class, 'vtc_quote_id');
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(VtcRideStatusHistory::class)->latest('created_at');
    }

    /** Start / end photos (collections vtc_ride_start, vtc_ride_end). */
    public function media(): MorphMany
    {
        return $this->morphMany(Media::class, 'mediable');
    }

    public function madRequest(): BelongsTo
    {
        return $this->belongsTo(VtcMadRequest::class, 'vtc_mad_request_id');
    }

    public function claims(): HasMany
    {
        return $this->hasMany(VtcDriverClaim::class);
    }

    public function dispatchOffers(): HasMany
    {
        return $this->hasMany(VtcDispatchOffer::class)->orderBy('id');
    }

    public function payments(): MorphMany
    {
        return $this->morphMany(Payment::class, 'payable');
    }

    public function isRoundTrip(): bool
    {
        return $this->return_type !== 'none';
    }

    public function isCancelled(): bool
    {
        return in_array($this->status, self::CANCELLED_STATUSES, true);
    }

    public function isFinished(): bool
    {
        return in_array($this->status, self::FINISHED_STATUSES, true);
    }

    public function hasStarted(): bool
    {
        return ! in_array($this->status, self::PRE_START_STATUSES, true);
    }

    public function amountDue(): float
    {
        return max(0, round((float) $this->final_price - (float) $this->amount_paid, 2));
    }

    public function scopeUpcoming($query)
    {
        return $query->whereIn('status', self::UPCOMING_STATUSES);
    }

    public function scopeHistory($query)
    {
        return $query->whereIn('status', self::FINISHED_STATUSES);
    }

    /**
     * Change status and keep the trail in one call.
     */
    public function transitionTo(string $status, ?string $reason = null, ?User $user = null, array $extra = []): void
    {
        $user ??= auth()->user();
        $from = $this->status;

        $this->update(array_merge($extra, ['status' => $status]));

        $this->statusHistory()->create([
            'from_status' => $from,
            'to_status' => $status,
            'changed_by' => $user?->id,
            'changed_by_type' => match (true) {
                $user?->isAdmin() => 'admin',
                $user !== null && $this->driver?->user_id === $user->id => 'driver',
                $user !== null => 'customer',
                default => 'system',
            },
            'reason' => $reason,
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
        ]);
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
