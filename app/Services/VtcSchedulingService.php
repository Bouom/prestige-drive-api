<?php

namespace App\Services;

use App\Models\DriverProfile;
use App\Models\Ride;
use App\Models\VtcRide;
use App\Support\FrenchDepartments;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * A driver's agenda across both service lines, and the VTC spacing rule
 * (vtc_spec.md §5.7, decision R5):
 *
 *   the next ride may start no sooner than max(2 h, travel time) after the
 *   end of the previous one — unless it picks up where the previous ride
 *   dropped off, in which case only overlapping is forbidden.
 *
 * Only admins may book a driver against this rule.
 */
class VtcSchedulingService
{
    private const LCP_FINISHED = ['completed', 'cancelled_by_customer', 'cancelled_by_driver', 'cancelled_by_admin', 'no_show'];

    /**
     * @return array{start: Carbon, end: Carbon, pickup: array{0: float, 1: float}, dropoff: array{0: float, 1: float}}
     */
    public function window(VtcRide|Ride $ride): array
    {
        $start = $ride->scheduled_at->copy();
        $duration = (int) ($ride->estimated_duration_min ?: 60);

        $hasReturn = $ride instanceof VtcRide ? $ride->isRoundTrip() : (bool) $ride->is_round_trip;
        if ($hasReturn && $ride->return_scheduled_at) {
            // estimated_duration covers both legs: the return leg is half of it.
            $legMinutes = $ride instanceof VtcRide ? (int) ceil($duration / 2) : $duration;
            $end = $ride->return_scheduled_at->copy()->addMinutes($legMinutes);
            // A round trip ends back at the pickup.
            $dropoff = [(float) $ride->pickup_latitude, (float) $ride->pickup_longitude];
        } else {
            $end = $start->copy()->addMinutes($duration);
            $dropoff = [(float) $ride->dropoff_latitude, (float) $ride->dropoff_longitude];
        }

        return [
            'start' => $start,
            'end' => $end,
            'pickup' => [(float) $ride->pickup_latitude, (float) $ride->pickup_longitude],
            'dropoff' => $dropoff,
        ];
    }

    /**
     * Everything the driver is booked on, both services.
     *
     * @return Collection<int, array{start: Carbon, end: Carbon, pickup: array, dropoff: array, reference: string, service: string}>
     */
    public function commitments(DriverProfile $driver, ?VtcRide $except = null): Collection
    {
        $vtc = VtcRide::where('driver_id', $driver->id)
            ->whereIn('status', [...VtcRide::DRIVER_ASSIGNED_STATUSES, 'in_progress'])
            ->when($except, fn ($q) => $q->where('id', '!=', $except->id))
            ->get()
            ->map(fn (VtcRide $r) => $this->window($r) + ['reference' => $r->booking_reference, 'service' => 'vtc']);

        $lcp = Ride::where('driver_id', $driver->id)
            ->whereNotIn('status', self::LCP_FINISHED)
            ->whereNotNull('scheduled_at')
            ->get()
            ->map(fn (Ride $r) => $this->window($r) + ['reference' => $r->booking_reference, 'service' => 'lcp']);

        return $vtc->concat($lcp)->values();
    }

    /**
     * The first commitment the ride would collide with, with a French
     * explanation, or null when the driver may take it.
     *
     * @return array{reference: string, service: string, message: string}|null
     */
    public function conflict(DriverProfile $driver, VtcRide $ride): ?array
    {
        $new = $this->window($ride);

        foreach ($this->commitments($driver, $ride) as $other) {
            if ($this->clashes($new, $other, $gap)) {
                return $gap === null
                    ? ['reference' => $other['reference'], 'service' => $other['service'], 'message' => "Chevauche la course {$other['reference']}."]
                    : $this->explain($other, $gap);
            }
        }

        return null;
    }

    /**
     * A VTC ride of the driver that an LCP ride would collide with under the
     * same spacing rule (vtc_spec.md R5: mixed LCP / VTC pairs follow the VTC
     * rule; LCP-vs-LCP keeps its own 30 min margin).
     */
    public function vtcRideClashingWith(DriverProfile $driver, Ride $ride): ?VtcRide
    {
        $new = $this->window($ride);

        return VtcRide::where('driver_id', $driver->id)
            ->whereIn('status', [...VtcRide::DRIVER_ASSIGNED_STATUSES, 'in_progress'])
            ->get()
            ->first(fn (VtcRide $other) => $this->clashes($new, $this->window($other), $gap));
    }

    /**
     * Whether two windows break the spacing rule. `$gap` is set to the minutes
     * required between them, or null when they overlap outright.
     *
     * @param  array{start: Carbon, end: Carbon, pickup: array, dropoff: array}  $new
     * @param  array{start: Carbon, end: Carbon, pickup: array, dropoff: array}  $other
     */
    private function clashes(array $new, array $other, ?int &$gap = null): bool
    {
        $gap = null;

        if ($new['end']->lte($other['start'])) {
            $gap = $this->requiredGap($new['dropoff'], $other['pickup']);

            return $new['end']->copy()->addMinutes($gap)->gt($other['start']);
        }
        if ($new['start']->gte($other['end'])) {
            $gap = $this->requiredGap($other['dropoff'], $new['pickup']);

            return $other['end']->copy()->addMinutes($gap)->gt($new['start']);
        }

        return true;
    }

    /**
     * Minutes needed between a drop-off and the next pickup.
     *
     * @param  array{0: float, 1: float}  $from
     * @param  array{0: float, 1: float}  $to
     */
    public function requiredGap(array $from, array $to): int
    {
        $km = FrenchDepartments::haversine($from[0], $from[1], $to[0], $to[1]);

        if ($km * 1000 <= (int) config('lcp.vtc.same_place_meters', 300)) {
            return 0;
        }

        $speed = max(10, (int) config('lcp.ride.average_speed_kmh', 50));
        $travel = (int) ceil($km / $speed * 60);

        return max((int) config('lcp.vtc.min_gap_minutes', 120), $travel);
    }

    private function explain(array $other, int $gap): array
    {
        $hours = intdiv($gap, 60).'h'.str_pad((string) ($gap % 60), 2, '0', STR_PAD_LEFT);

        return [
            'reference' => $other['reference'],
            'service' => $other['service'],
            'message' => "Moins de {$hours} d'écart avec la course {$other['reference']} (".$other['start']->format('d/m H:i').').',
        ];
    }
}
