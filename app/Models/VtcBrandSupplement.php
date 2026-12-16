<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VtcBrandSupplement extends Model
{
    protected $fillable = [
        'vtc_category_id',
        'vehicle_brand_id',
        'amount',
        'is_active',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(VtcCategory::class, 'vtc_category_id');
    }

    public function vehicleBrand(): BelongsTo
    {
        return $this->belongsTo(VehicleBrand::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
