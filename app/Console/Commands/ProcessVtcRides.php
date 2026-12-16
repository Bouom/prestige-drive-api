<?php

namespace App\Console\Commands;

use App\Models\VtcRide;
use App\Services\NotificationService;
use App\Services\VtcBookingService;
use Illuminate\Console\Command;

/**
 * Time-based VTC work, run every five minutes by the scheduler:
 *
 *  1. Unpaid card bookings older than lcp.vtc.pending_payment_ttl_minutes are released.
 *  2. T-24 h: client and driver receive each other's contact details.
 *  3. T-12 h: reminder to both — or, still without a driver, an admin alert.
 *
 * Each step stamps its own column, so a run can be repeated or missed
 * without sending anything twice or skipping a ride.
 */
class ProcessVtcRides extends Command
{
    protected $signature = 'vtc:process-rides';

    protected $description = 'VTC: release unpaid bookings, send T-24h contact details and T-12h reminders';

    public function handle(VtcBookingService $bookingService, NotificationService $notificationService): int
    {
        $released = $this->releaseUnpaid($bookingService);
        $details = $this->sendContactDetails($notificationService);
        [$reminders, $alerts] = $this->sendReminders($notificationService);

        $this->info("Unpaid released: {$released} · Details sent: {$details} · Reminders: {$reminders} · No-driver alerts: {$alerts}");

        return self::SUCCESS;
    }

    private function releaseUnpaid(VtcBookingService $bookingService): int
    {
        $cutoff = now()->subMinutes((int) config('lcp.vtc.pending_payment_ttl_minutes', 60));
        $count = 0;

        VtcRide::where('status', 'pending_payment')
            ->where('amount_paid', 0)
            ->where('created_at', '<', $cutoff)
            ->lazyById()->each(function (VtcRide $ride) use ($bookingService, &$count) {
                // Paid at Stripe but never confirmed (webhook missed or not configured yet): confirm it instead of cancelling.
                // Stripe unreachable: leave the ride for the next run.
                if ($bookingService->settlePaidCheckouts($ride) !== 'unpaid') {
                    return;
                }

                $bookingService->cancel($ride, 'cancelled_by_admin', 'Annulation automatique : paiement non effectué', null);
                $count++;
            });

        return $count;
    }

    private function sendContactDetails(NotificationService $notificationService): int
    {
        $hours = (int) config('lcp.vtc.details_hours_before', 24);
        $count = 0;

        VtcRide::with(['customer', 'driver.user', 'vehicle.vehicleModel.vehicleBrand', 'category', 'vehicleBrand'])
            ->whereIn('status', VtcRide::DRIVER_ASSIGNED_STATUSES)
            ->whereNotNull('driver_id')
            ->whereNull('details_sent_at')
            ->where('scheduled_at', '<=', now()->addHours($hours))
            ->lazyById()->each(function (VtcRide $ride) use ($notificationService, &$count) {
                // Stamp first: a mail failure must not resend every five minutes.
                $ride->update(['details_sent_at' => now()]);
                $notificationService->sendVtcContactDetails($ride);
                $count++;
            });

        return $count;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function sendReminders(NotificationService $notificationService): array
    {
        $hours = (int) config('lcp.vtc.reminder_hours_before', 12);
        $reminders = 0;
        $alerts = 0;

        // Immediate rides are handled by dispatch, not by reminders.
        VtcRide::with(['customer', 'driver.user', 'vehicle.vehicleModel.vehicleBrand', 'category', 'vehicleBrand'])
            ->whereIn('ride_type', ['scheduled', 'mad'])
            ->whereIn('status', VtcRide::DRIVER_ASSIGNED_STATUSES)
            ->whereNull('reminder_sent_at')
            ->whereBetween('scheduled_at', [now(), now()->addHours($hours)])
            ->lazyById()->each(function (VtcRide $ride) use ($notificationService, &$reminders) {
                $ride->update(['reminder_sent_at' => now()]);
                $notificationService->sendVtcReminder($ride);
                $reminders++;
            });

        VtcRide::with(['customer', 'category'])
            ->whereIn('ride_type', ['scheduled', 'mad'])
            ->whereIn('status', ['awaiting_driver', 'on_hold'])
            ->whereNull('no_driver_alert_sent_at')
            ->whereBetween('scheduled_at', [now(), now()->addHours($hours)])
            ->lazyById()->each(function (VtcRide $ride) use ($notificationService, &$alerts) {
                $ride->update(['no_driver_alert_sent_at' => now()]);
                $notificationService->notifyAdmin('vtc_no_driver', 'Course VTC sans chauffeur à moins de 12 h', [
                    'Référence' => $ride->booking_reference,
                    'Date' => $ride->scheduled_at->format('d/m/Y à H:i'),
                    'Catégorie' => $ride->category?->name,
                    'Départ' => $ride->pickup_address,
                    'Client' => $ride->customer?->full_name.' — '.$ride->customer?->phone,
                    'Statut' => $ride->status === 'on_hold' ? 'En attente (admin)' : 'Aucun chauffeur',
                ]);
                $alerts++;
            });

        return [$reminders, $alerts];
    }
}
