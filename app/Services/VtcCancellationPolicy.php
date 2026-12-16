<?php

namespace App\Services;

use App\Models\VtcRide;

/**
 * Client cancellation rules (vtc_spec.md §6.4, decision Q13).
 *
 * Scheduled rides keep the LCP two-step flow (client requests, admin
 * executes) because there is time for it. An immediate ride cannot wait for
 * an admin while a driver is already driving, so the client cancels it
 * himself:
 *
 *   no driver yet                         free
 *   ≤ free_minutes_after_accept (2 min)   free
 *   later, driver en route / on site      late_fee
 *
 * A scheduled ride cancelled within scheduled_free_hours_before (24 h) of
 * pickup also carries late_fee, applied when the admin executes it.
 */
class VtcCancellationPolicy
{
    /**
     * @return array{self_service: bool, fee: float, message: string}
     */
    public function forClient(VtcRide $ride): array
    {
        $fee = (float) config('lcp.vtc.cancellation.late_fee', 5);

        if ($ride->isFinished() || $ride->hasStarted()) {
            return ['self_service' => false, 'fee' => 0.0, 'message' => 'Cette course ne peut plus être annulée.'];
        }

        if ($ride->status === 'pending_payment' && (float) $ride->amount_paid <= 0) {
            return ['self_service' => true, 'fee' => 0.0, 'message' => 'Annulation gratuite (réservation non payée).'];
        }

        if ($ride->ride_type === 'immediate') {
            if (! $ride->driver_id) {
                return ['self_service' => true, 'fee' => 0.0, 'message' => 'Annulation gratuite : aucun chauffeur n\'a encore accepté.'];
            }

            $grace = (int) config('lcp.vtc.cancellation.free_minutes_after_accept', 2);
            if ($ride->accepted_at && $ride->accepted_at->gt(now()->subMinutes($grace))) {
                return ['self_service' => true, 'fee' => 0.0, 'message' => "Annulation gratuite (moins de {$grace} minutes après l'acceptation du chauffeur)."];
            }

            return [
                'self_service' => true,
                'fee' => $fee,
                'message' => 'Votre chauffeur est déjà en route : des frais d\'annulation de '.number_format($fee, 2, ',', ' ').' € s\'appliquent.',
            ];
        }

        $freeHours = (int) config('lcp.vtc.cancellation.scheduled_free_hours_before', 24);
        $late = $ride->scheduled_at->lte(now()->addHours($freeHours));

        return [
            'self_service' => false,
            'fee' => $late ? $fee : 0.0,
            'message' => $late
                ? "Demande d'annulation à moins de {$freeHours} h de la prise en charge : des frais de ".number_format($fee, 2, ',', ' ').' € s\'appliquent.'
                : 'Votre demande d\'annulation sera traitée par notre équipe, sans frais.',
        ];
    }

    /**
     * No-show: the client pays the minimum fare (TTC) of the category.
     */
    public function noShowFee(VtcRide $ride): float
    {
        $minimum = (float) ($ride->pricing['minimum_fare'] ?? config('lcp.ride.minimum_fare', 10));
        $tax = (float) ($ride->pricing['tax_rate'] ?? 20);

        return round($minimum * (1 + $tax / 100), 2);
    }

    public function noShowWaitMinutes(VtcRide $ride): int
    {
        return (int) config($ride->ride_type === 'immediate'
            ? 'lcp.vtc.cancellation.no_show_wait_minutes_immediate'
            : 'lcp.vtc.cancellation.no_show_wait_minutes_scheduled', 10);
    }
}
