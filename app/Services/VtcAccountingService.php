<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\User;
use App\Models\VtcClientCharge;
use App\Models\VtcDriverClaim;
use App\Models\VtcRide;
use DomainException;
use Illuminate\Support\Facades\DB;
use Stripe\PaymentIntent;
use Stripe\Stripe;

/**
 * Money movements of the VTC service:
 *
 *  - driver side, written to the shared driver ledger (service_line = vtc):
 *    his share of a completed ride, the cash he collected, his share of a
 *    late-cancellation / no-show fee, an accepted claim's compensation;
 *  - client side, `vtc_client_charges`: fees and accepted claims to take
 *    from the client's saved card (vtc_spec.md §7.4), charged off-session
 *    on an admin's click — never automatically.
 */
class VtcAccountingService
{
    public function __construct(
        private DriverLedgerService $ledger,
        private PricingService $pricing,
        private StripeCustomerService $stripeCustomers,
        private NotificationService $notifications,
    ) {}

    public function recordCompletion(VtcRide $ride): void
    {
        $this->ledger->recordForVtcRide($ride, 'payout_due', (float) $ride->driver_earnings, [
            'notes' => "Course VTC {$ride->booking_reference}",
        ]);

        // Cash went straight to the driver: he owes LCP its commission.
        if ($ride->payment_channel === 'cash') {
            $this->ledger->recordForVtcRide($ride, 'cash_collected', (float) $ride->final_price, [
                'notes' => "Espèces encaissées — course VTC {$ride->booking_reference}",
            ]);
        }
    }

    /**
     * A late cancellation or a no-show: the client owes the fee, the driver
     * who came gets it minus LCP's commission.
     *
     * @param  'cancellation_fee'|'no_show_fee'  $reason
     */
    public function recordFee(VtcRide $ride, string $reason, float $fee): void
    {
        if ($fee <= 0) {
            return;
        }

        VtcClientCharge::firstOrCreate(
            ['vtc_ride_id' => $ride->id, 'reason' => $reason, 'vtc_driver_claim_id' => null],
            [
                'user_id' => $ride->customer_id,
                'amount' => $fee,
                'description' => VtcClientCharge::REASON_LABELS[$reason]." — {$ride->booking_reference}",
            ]
        );

        if ($ride->driver_id) {
            $rate = (float) ($ride->pricing['platform_fee_rate'] ?? config('lcp.ride.commission_rate', 33.33));
            $earnings = $this->pricing->commissionFor($fee, $rate)['earnings'];

            $this->ledger->recordForVtcRide($ride, 'payout_due', $earnings, [
                'notes' => VtcClientCharge::REASON_LABELS[$reason]." — course VTC {$ride->booking_reference}",
            ]);
        }
    }

    /**
     * Accepted claim: the driver is compensated; when the client is at
     * fault, the amount is also put on the client's account to be charged.
     */
    public function grantClaim(VtcDriverClaim $claim, float $amount, bool $chargeClient): void
    {
        $ride = $claim->ride;

        DB::transaction(function () use ($claim, $ride, $amount, $chargeClient) {
            if ($amount > 0) {
                // One row per claim: a ride can carry several accepted claims, and
                // the (vtc_ride_id, type) key would silently drop the second.
                if ($ride->driver_id) {
                    $this->ledger->recordManual($ride->driver, 'driver_refund', $amount, null, [
                        'service_line' => 'vtc',
                        'notes' => 'Réclamation acceptée ('.VtcDriverClaim::TYPE_LABELS[$claim->type].") — {$ride->booking_reference}",
                    ]);
                }
            }

            if ($chargeClient && $amount > 0) {
                VtcClientCharge::firstOrCreate(
                    ['vtc_ride_id' => $ride->id, 'reason' => 'claim', 'vtc_driver_claim_id' => $claim->id],
                    [
                        'user_id' => $ride->customer_id,
                        'amount' => $amount,
                        'description' => 'Réclamation chauffeur ('.VtcDriverClaim::TYPE_LABELS[$claim->type].") — {$ride->booking_reference}",
                    ]
                );
            }
        });
    }

    /**
     * Charge the client's default saved card, off-session.
     *
     * @throws DomainException
     */
    public function charge(VtcClientCharge $charge, User $admin): VtcClientCharge
    {
        // The row stays locked until Stripe has answered: a double click or a
        // second admin waits, then finds the charge already processed.
        [$result, $failure] = DB::transaction(fn () => $this->chargeLocked(
            VtcClientCharge::whereKey($charge->id)->lockForUpdate()->firstOrFail(),
            $admin
        ));

        // Thrown after the commit, or the recorded failure would be rolled back with it.
        if ($failure) {
            throw new DomainException($failure);
        }

        return $result;
    }

    /**
     * @return array{0: VtcClientCharge, 1: ?string} the charge and, when Stripe refused, the message
     */
    private function chargeLocked(VtcClientCharge $charge, User $admin): array
    {
        if ($charge->status !== 'pending' && $charge->status !== 'failed') {
            throw new DomainException('Ce montant a déjà été traité.');
        }

        $client = $charge->user;
        $card = $client->paymentMethods()->orderByDesc('is_default')->latest()->first();
        if (! $card?->gateway_payment_method_id) {
            throw new DomainException('Aucune carte enregistrée pour ce client : réglez ce montant manuellement.');
        }

        Stripe::setApiKey(config('services.stripe.sandbox')
            ? config('services.stripe.test_secret', config('services.stripe.secret'))
            : config('services.stripe.secret'));

        try {
            $intent = PaymentIntent::create([
                'amount' => (int) round((float) $charge->amount * 100),
                'currency' => 'eur',
                'customer' => $this->stripeCustomers->customerIdFor($client),
                'payment_method' => $card->gateway_payment_method_id,
                'off_session' => true,
                'confirm' => true,
                'description' => $charge->description,
                'metadata' => ['vtc_client_charge_id' => $charge->id, 'vtc_ride_id' => $charge->vtc_ride_id],
            ], [
                // Same key if the request is replayed (crash, timeout); a new one
                // after a recorded failure so a retry is not answered with the old decline.
                'idempotency_key' => "vtc-charge-{$charge->id}-".($charge->processed_at?->timestamp ?? 0),
            ]);
        } catch (\Exception $e) {
            $charge->update(['status' => 'failed', 'failure_message' => $e->getMessage(), 'processed_at' => now(), 'processed_by' => $admin->id]);

            return [$charge->fresh(), 'Le prélèvement a échoué : '.$e->getMessage()];
        }

        $payment = Payment::create([
            'payable_type' => VtcRide::class,
            'payable_id' => $charge->vtc_ride_id,
            'user_id' => $client->id,
            'amount' => $charge->amount,
            'currency' => 'eur',
            'status' => $intent->status === 'succeeded' ? 'succeeded' : 'pending',
            'gateway' => 'stripe',
            'captured_at' => $intent->status === 'succeeded' ? now() : null,
            'metadata' => ['stripe_payment_intent_id' => $intent->id, 'service' => 'vtc', 'reason' => $charge->reason],
        ]);

        $charge->update([
            'status' => $intent->status === 'succeeded' ? 'charged' : 'failed',
            'payment_id' => $payment->id,
            'failure_message' => $intent->status === 'succeeded' ? null : 'Statut Stripe : '.$intent->status,
            'processed_at' => now(),
            'processed_by' => $admin->id,
        ]);

        if ($intent->status === 'succeeded') {
            $this->notifications->sendVtcInApp($client, 'Prélèvement effectué', number_format((float) $charge->amount, 2, ',', ' ')." € ont été prélevés : {$charge->description}.", $charge->ride);
        }

        return [$charge->fresh(), null];
    }
}
