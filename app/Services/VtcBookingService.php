<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\PromoCode;
use App\Models\User;
use App\Models\VtcQuote;
use App\Models\VtcRide;
use DomainException;
use Illuminate\Support\Facades\DB;
use Stripe\Checkout\Session as CheckoutSession;
use Stripe\Stripe;

/**
 * Turns a VTC simulation into a booking and drives its money-related
 * transitions. The price is always re-derived on the server and must match
 * what the client was shown, exactly as LCP's resolveBookingPrice() does.
 */
class VtcBookingService
{
    /** An immediate simulation is only bookable for this long. */
    private const IMMEDIATE_QUOTE_MAX_AGE_MINUTES = 30;

    public function __construct(
        private VtcPricingService $pricingService,
        private NotificationService $notificationService,
        private VtcDispatchService $dispatch,
        private VtcAccountingService $accounting,
    ) {}

    /**
     * Re-price the selection for the client who is about to book.
     *
     * A guest simulation becomes the client's at booking, and the client may
     * hold a personal discount the guest price did not include. Rather than
     * refusing the booking, the selection is updated and the caller asks the
     * client to confirm the new amount.
     *
     * @return bool true when the price changed
     */
    public function syncSelectionFor(User $customer, VtcQuote $quote): bool
    {
        if (! $quote->selected_vtc_category_id || $quote->converted_to_vtc_ride_id) {
            return false;
        }

        if ($quote->user_id === null) {
            $quote->update(['user_id' => $customer->id]);
        }

        $pricing = $this->priceSelection($quote, $customer);
        if (abs($pricing['final_total'] - (float) $quote->selected_price) <= 0.009) {
            return false;
        }

        $quote->update([
            'selected_pricing' => $pricing,
            'selected_price' => $pricing['final_total'],
            'selected_at' => now(),
        ]);

        return true;
    }

    private function priceSelection(VtcQuote $quote, User $customer): array
    {
        return $this->pricingService->price(
            $quote->selectedCategory()->with('pricingRule')->firstOrFail(),
            $quote->pricingTrip(),
            $quote->selected_vehicle_brand_id,
            $customer,
            $quote->discount_code,
            $quote->customer_type,
        );
    }

    /**
     * @param  'card'|'cash'  $paymentChannel
     *
     * @throws DomainException with a client-facing French message
     */
    public function book(User $customer, VtcQuote $quote, string $paymentChannel, ?string $notes, bool $acceptsMarketing): VtcRide
    {
        return DB::transaction(function () use ($customer, $quote, $paymentChannel, $notes, $acceptsMarketing) {
            $quote = VtcQuote::whereKey($quote->id)->lockForUpdate()->firstOrFail();

            $this->assertBookable($customer, $quote);

            $category = $quote->selectedCategory;
            $pricing = $this->priceSelection($quote, $customer);

            // Prices or discounts changed since the client saw the figure.
            if (abs($pricing['final_total'] - (float) $quote->selected_price) > 0.009) {
                throw new DomainException('Le prix a changé depuis votre simulation, veuillez générer une nouvelle simulation.');
            }

            $isCash = $paymentChannel === 'cash';
            $promo = collect($pricing['discounts'])->firstWhere('source', 'promo_code');

            $ride = VtcRide::create([
                'vtc_quote_id' => $quote->id,
                'customer_id' => $customer->id,
                'company_id' => $customer->isCompany() ? $customer->companies()->value('companies.id') : null,
                'ride_type' => $quote->ride_type,
                'vtc_category_id' => $category->id,
                'vehicle_brand_id' => $pricing['vehicle_brand_id'],
                'pickup_address' => $quote->pickup_address,
                'pickup_latitude' => $quote->pickup_latitude,
                'pickup_longitude' => $quote->pickup_longitude,
                'dropoff_address' => $quote->dropoff_address,
                'dropoff_latitude' => $quote->dropoff_latitude,
                'dropoff_longitude' => $quote->dropoff_longitude,
                'stops' => $quote->stops,
                'estimated_distance_km' => $quote->estimated_distance_km,
                'estimated_duration_min' => $quote->estimated_duration_min,
                // "Maintenant" means now at booking time, not when the quote was made.
                'scheduled_at' => $quote->ride_type === 'immediate' ? now() : $quote->scheduled_at,
                'requires_date_confirmation' => $quote->requires_date_confirmation,
                'return_type' => $quote->return_type,
                'return_scheduled_at' => $quote->return_scheduled_at,
                'passenger_count' => $quote->passenger_count,
                'luggage_cabin' => $quote->luggage_cabin,
                'luggage_hold' => $quote->luggage_hold,
                'booking_for_other' => $quote->booking_for_other,
                'passenger_name' => $quote->passenger_name,
                'passenger_phone' => $quote->passenger_phone,
                'customer_notes' => $notes,
                'fare' => $pricing['fare'],
                'brand_supplement' => $pricing['brand_supplement'],
                'discount_code' => $promo['code'] ?? null,
                'discount_amount' => $pricing['total_discounts'],
                'subtotal' => $pricing['subtotal_after_discounts'],
                'taxes' => $pricing['tax_amount'],
                'final_price' => $pricing['final_total'],
                'platform_fee' => $pricing['platform_fee_amount'],
                'driver_earnings' => $pricing['driver_earnings'],
                'pricing' => $pricing,
                'payment_channel' => $paymentChannel,
                'payment_status' => 'pending',
                // Cash is settled with the driver: the booking is firm at once.
                // Card waits for the Stripe payment.
                'status' => $isCash ? 'awaiting_driver' : 'pending_payment',
                'confirmed_at' => $isCash ? now() : null,
                'terms_accepted_at' => now(),
                'accepts_marketing' => $acceptsMarketing || $quote->accepts_marketing,
            ]);

            $ride->statusHistory()->create([
                'from_status' => null,
                'to_status' => $ride->status,
                'changed_by' => $customer->id,
                'changed_by_type' => 'customer',
                'reason' => $isCash ? 'Réservation (paiement en espèces)' : 'Réservation en attente de paiement',
                'ip_address' => request()?->ip(),
                'user_agent' => request()?->userAgent(),
            ]);

            $quote->update(['converted_to_vtc_ride_id' => $ride->id, 'user_id' => $quote->user_id ?? $customer->id]);

            if ($promo && $pricing['total_discounts'] > 0) {
                PromoCode::where('code', strtoupper($promo['code']))->first()?->incrementUsage();
            }

            if ($isCash) {
                DB::afterCommit(fn () => $this->confirmed($ride->fresh()));
            }

            return $ride;
        });
    }

    /**
     * Record a captured card payment; the first one makes the booking firm.
     */
    public function applyPayment(VtcRide $ride, float $amount): void
    {
        DB::transaction(function () use ($ride, $amount) {
            $ride = VtcRide::whereKey($ride->id)->lockForUpdate()->firstOrFail();

            $amountPaid = round((float) $ride->amount_paid + $amount, 2);
            $updates = [
                'amount_paid' => $amountPaid,
                'payment_status' => $amountPaid >= (float) $ride->final_price ? 'paid' : 'pending',
            ];

            if ($ride->status === 'pending_payment') {
                $ride->transitionTo('awaiting_driver', 'Paiement par carte validé', null, array_merge($updates, ['confirmed_at' => now()]));
                DB::afterCommit(fn () => $this->confirmed($ride->fresh()));

                return;
            }

            $ride->update($updates);
        });
    }

    /**
     * Apply a payment Stripe reports as captured. The one place that does it,
     * shared by the browser return (verify), the Stripe webhook and the
     * unpaid-release safety net, so whichever arrives first wins and the
     * others change nothing.
     *
     * @return bool true when this call applied the money, false when it had already been applied
     */
    public function settleCapturedPayment(Payment $payment): bool
    {
        return DB::transaction(function () use ($payment) {
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            // Already applied. (A payment marked succeeded by the generic LCP
            // /payments/verify-checkout endpoint was never applied to the VTC
            // ride, which is then still pending_payment: apply it here.)
            if ($payment->status === 'succeeded' && $payment->payable->status !== 'pending_payment') {
                return false;
            }

            $payment->update(['status' => 'succeeded', 'captured_at' => now()]);
            $this->applyPayment($payment->payable, (float) $payment->amount);

            return true;
        });
    }

    /**
     * Ask Stripe about the Checkout sessions opened for a ride and apply the
     * ones that were paid but never confirmed (the client closed the tab
     * before the redirect). The Stripe webhook is the primary path; this is the
     * safety net for a webhook that never arrived.
     *
     * @return 'paid'|'unpaid'|'unknown' unknown = Stripe unreachable: do not conclude anything
     */
    public function settlePaidCheckouts(VtcRide $ride): string
    {
        $payments = Payment::where('payable_type', VtcRide::class)
            ->where('payable_id', $ride->id)
            ->where('status', 'pending')
            ->get()
            ->filter(fn (Payment $p) => ! empty($p->metadata['stripe_checkout_session_id'] ?? null));

        if ($payments->isEmpty()) {
            return 'unpaid';
        }

        Stripe::setApiKey(config('services.stripe.sandbox')
            ? config('services.stripe.test_secret', config('services.stripe.secret'))
            : config('services.stripe.secret'));

        $result = 'unpaid';
        foreach ($payments as $payment) {
            try {
                $session = CheckoutSession::retrieve($payment->metadata['stripe_checkout_session_id']);
            } catch (\Exception $e) {
                report($e);

                return 'unknown';
            }

            if ($session->payment_status !== 'paid') {
                continue;
            }

            $this->settleCapturedPayment($payment);
            $result = 'paid';
        }

        return $result;
    }

    /**
     * Before opening a new Checkout session for a ride, deal with the ones
     * opened earlier (the client came back to pay again): a session left open
     * is still payable and would charge twice. Each earlier session is
     * retrieved from Stripe; a paid one is applied, an open one is expired and
     * its Payment row cancelled.
     *
     * @return 'paid'|'cleared' paid = money already received, do not open another session
     *
     * @throws \Throwable when Stripe cannot be reached or refuses to expire a session: opening a
     *                    second one without knowing would risk a double payment
     */
    public function supersedePendingCheckouts(VtcRide $ride): string
    {
        $payments = Payment::where('payable_type', VtcRide::class)
            ->where('payable_id', $ride->id)
            ->where('status', 'pending')
            ->get()
            ->filter(fn (Payment $p) => ! empty($p->metadata['stripe_checkout_session_id'] ?? null));

        $paid = false;
        foreach ($payments as $payment) {
            $session = CheckoutSession::retrieve($payment->metadata['stripe_checkout_session_id']);

            if ($session->payment_status === 'paid') {
                $this->settleCapturedPayment($payment);
                $paid = true;

                continue;
            }

            if ($session->status === 'open') {
                $session->expire();
            }

            $payment->update(['status' => 'cancelled']);
        }

        return $paid ? 'paid' : 'cleared';
    }

    /**
     * Cancel and notify. Refunds of what was paid are handled by accounting
     * (payments dashboard), never automatically.
     */
    public function cancel(VtcRide $ride, string $status, string $reason, ?User $by, float $fee = 0.0): void
    {
        $this->dispatch->stop($ride);

        $ride->transitionTo($status, $reason, $by, [
            'cancelled_at' => now(),
            'cancellation_reason' => $reason,
            'cancellation_fee' => $fee,
        ]);

        // Fee owed by the client, shared with the driver who came.
        $this->accounting->recordFee($ride->fresh(), 'cancellation_fee', $fee);

        $this->notificationService->sendVtcCancelled($ride->fresh());
    }

    /**
     * The booking is firm: tell the client, and look for a driver straight
     * away when the ride is immediate.
     */
    private function confirmed(VtcRide $ride): void
    {
        $this->notificationService->sendVtcBookingConfirmed($ride);

        if ($ride->ride_type === 'immediate') {
            $this->dispatch->start($ride);
        }
    }

    private function assertBookable(User $customer, VtcQuote $quote): void
    {
        if ($quote->user_id && $quote->user_id !== $customer->id) {
            throw new DomainException('Cette simulation appartient à un autre compte.');
        }

        if ($quote->converted_to_vtc_ride_id) {
            throw new DomainException('Cette simulation a déjà été réservée.');
        }

        if (! $quote->selected_vtc_category_id || $quote->selected_price === null) {
            throw new DomainException('Choisissez une catégorie de véhicule avant de réserver.');
        }

        if ($quote->isExpired()) {
            throw new DomainException('Cette simulation a expiré, veuillez en générer une nouvelle.');
        }

        if ($quote->ride_type === 'immediate'
            && $quote->created_at->lt(now()->subMinutes(self::IMMEDIATE_QUOTE_MAX_AGE_MINUTES))) {
            throw new DomainException('Pour une course immédiate, veuillez relancer la simulation.');
        }

        if ($quote->ride_type === 'scheduled' && $quote->scheduled_at->isPast()) {
            throw new DomainException('La date de départ est passée, veuillez générer une nouvelle simulation.');
        }

        $category = $quote->selectedCategory;
        if (! $category || ! $category->is_active) {
            throw new DomainException('Cette catégorie n\'est plus disponible.');
        }

        if (! $category->fits($quote->passenger_count, $quote->totalLuggage())) {
            throw new DomainException('Cette catégorie ne peut pas accueillir le nombre de passagers ou de bagages demandé.');
        }
    }
}
