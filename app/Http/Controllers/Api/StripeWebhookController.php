<?php

namespace App\Http\Controllers\Api;

use App\Models\Payment;
use App\Models\VtcRide;
use App\Services\NotificationService;
use App\Services\VtcBookingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use UnexpectedValueException;

/**
 * Receives Stripe's server-to-server events.
 *
 * A card payment must count even when the client never returns to the site
 * (closed tab, lost redirect). Today only VTC Checkout payments are applied;
 * every other event is acknowledged and ignored so Stripe stops retrying.
 *
 * @tags Paiements
 *
 * @unauthenticated
 */
class StripeWebhookController extends BaseController
{
    public function __construct(
        private readonly VtcBookingService $bookingService,
        private readonly NotificationService $notificationService,
    ) {}

    /**
     * Stripe webhook endpoint (signature-verified, no login).
     */
    public function handle(Request $request): JsonResponse
    {
        $secret = config('services.stripe.webhook.secret');

        if (empty($secret)) {
            Log::warning('Stripe webhook refused: STRIPE_WEBHOOK_SECRET is not configured.');

            return $this->sendError('Webhook non configuré.', [], 503);
        }

        try {
            $event = Webhook::constructEvent(
                $request->getContent(),
                (string) $request->header('Stripe-Signature', ''),
                $secret,
                (int) config('services.stripe.webhook.tolerance', 300),
            );
        } catch (SignatureVerificationException|UnexpectedValueException $e) {
            return $this->sendError('Signature invalide.', [], 400);
        }

        if (in_array($event->type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
            try {
                $this->checkoutPaid($event->data->object);
            } catch (\Throwable $e) {
                // A 5xx makes Stripe retry later; the payment is never lost.
                report($e);

                return $this->sendError('Traitement du paiement impossible.', [], 500);
            }
        }

        return response()->json(['success' => true, 'data' => ['received' => true], 'message' => 'Événement reçu.']);
    }

    private function checkoutPaid($session): void
    {
        if (($session['mode'] ?? 'payment') !== 'payment' || ($session['payment_status'] ?? null) !== 'paid') {
            return;
        }

        $payment = Payment::where('payable_type', VtcRide::class)
            ->whereJsonContains('metadata->stripe_checkout_session_id', $session['id'] ?? null)
            ->first();

        if (! $payment) {
            return;
        }

        if (! $this->bookingService->settleCapturedPayment($payment)) {
            return;
        }

        $ride = $payment->payable()->first();

        // Paid after the booking had been released: the money is in, the ride is not.
        if ($ride && $ride->isCancelled()) {
            $ride->loadMissing('customer');
            $this->notificationService->notifyAdmin(
                'vtc_payment_on_cancelled_ride',
                'Paiement reçu sur une course VTC annulée',
                [
                    'Référence course' => $ride->booking_reference,
                    'Client' => $ride->customer?->email,
                    'Montant payé' => number_format((float) $payment->amount, 2).' €',
                    'Action' => 'Rembourser le client ou rétablir la course.',
                ]
            );
        }
    }
}
