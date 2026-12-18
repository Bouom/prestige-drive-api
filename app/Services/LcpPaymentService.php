<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\Ride;
use Illuminate\Support\Facades\DB;

/**
 * Applies a captured card payment to an LCP (driver-only) ride.
 *
 * One place shared by every way the news can arrive — the browser return
 * (`/payments/verify-session`) and Stripe's webhook — so whichever comes
 * first wins and the others change nothing: the payment row is locked and
 * only the first caller counts the money.
 */
class LcpPaymentService
{
    public function __construct(private readonly NotificationService $notificationService) {}

    /**
     * @return bool true when this call counted the payment, false when it was already counted
     */
    public function settleCapturedPayment(Payment $payment): bool
    {
        return DB::transaction(function () use ($payment) {
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($payment->status === 'succeeded') {
                return false;
            }

            $payment->update([
                'status' => 'succeeded',
                'captured_at' => now(),
            ]);

            if ($payment->payable instanceof Ride) {
                $this->applyRidePayment($payment->payable, (float) $payment->amount);
            }

            return true;
        });
    }

    /**
     * Add a successful payment to a ride's running balance, marking it fully
     * paid once the cumulative amount reaches the final price.
     */
    private function applyRidePayment(Ride $ride, float $amount): void
    {
        $ride = Ride::whereKey($ride->id)->lockForUpdate()->firstOrFail();

        $amountPaid = round((float) $ride->amount_paid + $amount, 2);
        $isFullyPaid = $amountPaid >= (float) $ride->final_price;

        $updates = [
            'amount_paid' => $amountPaid,
            'payment_status' => $isFullyPaid ? 'paid' : 'authorized',
        ];

        // A pending ride that has just received money is confirmed and opened to the drivers pool.
        $wasPending = in_array($ride->status, ['pending', 'quote'], true);
        if ($wasPending) {
            $updates['status'] = 'confirmed';
            $updates['date_confirmed_at'] = now();
        }

        $ride->update($updates);

        if ($wasPending) {
            $ride->recordStatusChange('confirmed', 'Paiement en ligne validé');
            $this->notificationService->notifyActiveDriversRideAvailable($ride->fresh());
        }

        $ride->loadMissing('customer');
        $this->notificationService->notifyAdmin(
            'payment_received',
            'Paiement reçu',
            [
                'Client' => $ride->customer->full_name.' ('.$ride->customer->email.')',
                'Référence course' => $ride->booking_reference,
                'Montant payé' => number_format($amount, 2).' €',
                'Solde restant' => number_format(max(0, (float) $ride->final_price - $amountPaid), 2).' €',
                'Statut' => $isFullyPaid ? 'Entièrement payée' : 'Paiement partiel',
            ]
        );
    }
}
