<?php

namespace App\Services;

use App\Models\VtcFlatRate;
use App\Models\VtcPriceAdjustment;
use App\Models\VtcZone;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Which forfait (fixed price) a trip falls under, and which time / day
 * rules ("globe %") apply to it.
 *
 * A forfait matches when the pickup is in its departure zone and the
 * drop-off in its arrival zone — or the reverse for a two-way forfait.
 * Postal codes come from the server (LocationService::postalCodeAt), looked
 * up only when a postal-code zone is actually involved.
 */
class VtcFlatRateService
{
    public function __construct(private LocationService $location) {}

    /**
     * @param  array{latitude: float, longitude: float, address?: ?string}  $from
     * @param  array{latitude: float, longitude: float, address?: ?string}  $to
     */
    public function match(array $from, array $to): ?VtcFlatRate
    {
        $rates = VtcFlatRate::with(['origin', 'destination'])
            ->where('is_active', true)
            ->where('price', '>', 0)
            ->whereHas('origin', fn ($q) => $q->where('is_active', true))
            ->whereHas('destination', fn ($q) => $q->where('is_active', true))
            ->get();

        $found = null;
        if ($rates->isNotEmpty()) {
            $fromCode = $this->lazyPostalCode($from);
            $toCode = $this->lazyPostalCode($to);
            $in = fn (VtcZone $zone, array $point, callable $code) => $zone->contains(
                $point['latitude'], $point['longitude'], $zone->kind === 'postal_codes' ? $code() : null
            );

            $found = $rates->first(fn (VtcFlatRate $rate) => ($in($rate->origin, $from, $fromCode) && $in($rate->destination, $to, $toCode))
                || ($rate->bidirectional && $in($rate->origin, $to, $toCode) && $in($rate->destination, $from, $fromCode)));
        }

        // No memo: the service may live across requests (queue worker) and
        // admin edits must apply at once. Postal codes are cached upstream.
        return $found;
    }

    /**
     * Zones containing a point (admin tester).
     *
     * @param  array{latitude: float, longitude: float, address?: ?string}  $point
     * @return Collection<int, VtcZone>
     */
    public function zonesAt(array $point): Collection
    {
        $code = $this->lazyPostalCode($point);

        return VtcZone::active()->orderBy('sort_order')->get()
            ->filter(fn (VtcZone $zone) => $zone->contains($point['latitude'], $point['longitude'], $zone->kind === 'postal_codes' ? $code() : null))
            ->values();
    }

    /**
     * Sum of the percentages of every active rule whose window contains the pickup.
     *
     * @param  'flat_rate'|'meter'  $mode
     * @return array{percent: float, rules: string[]}
     */
    public function adjustmentAt(CarbonInterface $pickupAt, string $mode): array
    {
        $at = $pickupAt->copy()->setTimezone(config('app.timezone', 'Europe/Paris'));

        $matching = VtcPriceAdjustment::active()->get()->filter(fn (VtcPriceAdjustment $rule) => $rule->matches($at, $mode));

        return [
            'percent' => round((float) $matching->sum('percent'), 2),
            'rules' => $matching->map(fn ($rule) => $rule->name.' ('.($rule->percent > 0 ? '+' : '').(float) $rule->percent.' %)')->values()->all(),
        ];
    }

    /** @return callable(): ?string */
    private function lazyPostalCode(array $point): callable
    {
        $code = false;

        return function () use (&$code, $point) {
            if ($code === false) {
                $code = $this->location->postalCodeAt($point['latitude'], $point['longitude'], $point['address'] ?? null)['postal_code'];
            }

            return $code;
        };
    }
}
