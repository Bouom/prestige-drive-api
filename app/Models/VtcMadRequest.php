<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class VtcMadRequest extends Model
{
    protected $fillable = [
        'uuid',
        'reference',
        'user_id',
        'contact_name',
        'email',
        'phone',
        'vtc_category_id',
        'start_address',
        'start_latitude',
        'start_longitude',
        'start_at',
        'end_at',
        'passenger_count',
        'details',
        'status',
        'quoted_price',
        'quote_message',
        'quoted_at',
        'quoted_by',
        'quote_valid_until',
        'decline_reason',
        'admin_notes',
    ];

    protected $casts = [
        'start_latitude' => 'decimal:8',
        'start_longitude' => 'decimal:8',
        'start_at' => 'datetime',
        'end_at' => 'datetime',
        'passenger_count' => 'integer',
        'quoted_price' => 'decimal:2',
        'quoted_at' => 'datetime',
        'quote_valid_until' => 'datetime',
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

    /** MAD-YYYYMMDD-XXXXX, the reference drivers quote to ask for the ride. */
    public static function newReference(): string
    {
        do {
            $reference = 'MAD-'.now()->format('Ymd').'-'.strtoupper(Str::random(5));
        } while (static::where('reference', $reference)->exists());

        return $reference;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(VtcCategory::class, 'vtc_category_id');
    }

    public function stops(): HasMany
    {
        return $this->hasMany(VtcMadStop::class)->orderBy('position');
    }

    public function ride(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(VtcRide::class);
    }

    public function quoter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'quoted_by');
    }

    /** Sum of the time spent at each stop, in minutes. */
    public function totalDurationMinutes(): int
    {
        return (int) $this->stops->sum('duration_minutes');
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
