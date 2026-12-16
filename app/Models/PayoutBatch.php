<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class PayoutBatch extends Model
{
    protected $fillable = [
        'uuid',
        'period_start',
        'period_end',
        'status',
        'total_lcp',
        'total_vtc',
        'total',
        'created_by',
        'validated_by',
        'validated_at',
        'paid_by',
        'paid_at',
        'notes',
    ];

    protected $casts = [
        'period_start' => 'date',
        'period_end' => 'date',
        'total_lcp' => 'decimal:2',
        'total_vtc' => 'decimal:2',
        'total' => 'decimal:2',
        'validated_at' => 'datetime',
        'paid_at' => 'datetime',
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

    public function items(): HasMany
    {
        return $this->hasMany(PayoutBatchItem::class);
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
