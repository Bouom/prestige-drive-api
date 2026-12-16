<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class VtcCompanyAssociate extends Model
{
    use SoftDeletes;

    public const ROLE_LABELS = [
        'gerant' => 'Gérant(e)',
        'co_gerant' => 'Co-gérant(e)',
        'associe' => 'Associé(e)',
        'representant' => 'Représentant légal',
    ];

    protected $fillable = [
        'uuid',
        'vtc_provider_profile_id',
        'role',
        'person_type',
        'first_name',
        'last_name',
        'birth_date',
        'birth_place',
        'address',
        'postal_code',
        'city',
        'phone',
        'share_percent',
    ];

    protected $casts = [
        'birth_date' => 'date',
        'share_percent' => 'decimal:2',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($associate) {
            if (empty($associate->uuid)) {
                $associate->uuid = (string) Str::uuid();
            }
        });
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(VtcProviderProfile::class, 'vtc_provider_profile_id');
    }

    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }

    public function fullName(): string
    {
        return trim(($this->first_name ?? '').' '.$this->last_name);
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
