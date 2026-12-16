<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Time / day price rule ("globe %"): a signed percentage applied to VTC
 * prices whose pickup falls in its window.
 */
class VtcPriceAdjustment extends Model
{
    protected $fillable = ['uuid', 'name', 'percent', 'days', 'start_time', 'end_time', 'applies_to', 'is_active'];

    protected $casts = [
        'percent' => 'decimal:2',
        'days' => 'array',
        'is_active' => 'boolean',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($rule) {
            if (empty($rule->uuid)) {
                $rule->uuid = (string) Str::uuid();
            }
        });
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Whether a pickup at this moment falls in the window. A window ending
     * before it starts runs past midnight and belongs to its start day.
     */
    public function matches(CarbonInterface $at, string $mode): bool
    {
        if ($this->applies_to !== 'all' && $this->applies_to !== $mode) {
            return false;
        }

        $days = array_map('intval', $this->days ?? []);
        $time = $at->format('H:i:s');
        $start = substr((string) $this->start_time, 0, 8);
        $end = substr((string) $this->end_time, 0, 8);

        if ($start <= $end) {
            return in_array($at->dayOfWeekIso, $days, true) && $time >= $start && $time < $end;
        }

        // Overnight: evening part on the start day, morning part on the next day.
        return (in_array($at->dayOfWeekIso, $days, true) && $time >= $start)
            || (in_array($at->copy()->subDay()->dayOfWeekIso, $days, true) && $time < $end);
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
