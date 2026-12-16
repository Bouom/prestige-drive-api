<?php

namespace App\Http\Controllers\Api\Vtc;

use App\Http\Controllers\Api\BaseController;
use App\Http\Requests\Vtc\StoreVtcRideRequest;
use App\Http\Resources\VtcRideResource;
use App\Models\Payment;
use App\Models\VtcQuote;
use App\Models\VtcRide;
use App\Services\NotificationService;
use App\Services\VtcBookingService;
use App\Services\VtcCancellationPolicy;
use App\Services\VtcDispatchService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Stripe\Checkout\Session as CheckoutSession;
use Stripe\Stripe;

class VtcRideController extends BaseController
{
    private const RELATIONS = ['customer', 'category', 'vehicleBrand', 'driver.user', 'vehicle.vehicleModel.vehicleBrand'];

    public function __construct(
        private VtcBookingService $bookingService,
        private NotificationService $notificationService,
        private VtcCancellationPolicy $cancellationPolicy,
        private VtcDispatchService $dispatch,
    ) {}

    /**
     * The client's VTC bookings. `scope`: upcoming | history | all (default).
     *
     * @tags VTC
     *
     * @authenticated
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate(['scope' => 'sometimes|in:upcoming,history,pending,all']);

        $rides = VtcRide::with(self::RELATIONS)
            ->where('customer_id', $request->user()->id)
            ->when($request->scope === 'upcoming', fn ($q) => $q->upcoming()->orderBy('scheduled_at'))
            ->when($request->scope === 'history', fn ($q) => $q->history()->orderByDesc('scheduled_at'))
            ->when($request->scope === 'pending', fn ($q) => $q->where('status', 'pending_payment')->latest())
            ->when(! in_array($request->scope, ['upcoming', 'history', 'pending'], true), fn ($q) => $q->latest())
            ->paginate($request->input('per_page', 15));

        return VtcRideResource::collection($rides);
    }

    /**
     * @tags VTC
     *
     * @authenticated
     */
    public function show(Request $request, string $uuid): JsonResponse
    {
        // The client polls an immediate ride while a driver is searched for:
        // let overdue offers move on.
        $this->dispatch->tick();

        $ride = $this->ownRide($request, $uuid);

        return $this->sendResponse(new VtcRideResource($ride->load(self::RELATIONS)), 'Réservation VTC récupérée avec succès.');
    }

    /**
     * Book a VTC ride from a simulation with a selected category.
     *
     * Cash: the booking is firm at once. Card: the booking waits in
     * `pending_payment` until POST /vtc/rides/{uuid}/checkout is paid.
     * Answers 409 when the price had to be updated for this client (personal
     * discount on a guest simulation): show the new price and resubmit.
     *
     * @tags VTC
     *
     * @authenticated
     */
    public function store(StoreVtcRideRequest $request): JsonResponse
    {
        $user = $request->user();

        if (config('lcp.vtc.require_card_on_file') && ! $user->paymentMethods()->exists()) {
            return $this->sendError(
                'Vous devez enregistrer une carte bancaire avant de réserver, même pour un paiement en espèces.',
                ['code' => 'card_required'],
                422
            );
        }

        // Full postal address is required for a VTC booking (vtc_spec.md §4.5).
        $address = [];
        foreach (['address', 'postal_code', 'city', 'country'] as $field) {
            $value = trim((string) ($request->input($field) ?: $user->{$field}));
            if ($value === '') {
                return $this->sendError(
                    'Veuillez compléter votre adresse (rue, code postal, ville, pays).',
                    ['code' => 'address_required'],
                    422
                );
            }
            $address[$field] = $value;
        }
        $user->update($address);

        $quote = VtcQuote::where('uuid', $request->quote_id)->firstOrFail();

        if ($this->bookingService->syncSelectionFor($user, $quote)) {
            return $this->sendError(
                'Le prix a été mis à jour pour votre compte. Veuillez vérifier le nouveau montant et confirmer.',
                ['code' => 'price_updated', 'new_price' => (float) $quote->fresh()->selected_price],
                409
            );
        }

        try {
            $ride = $this->bookingService->book(
                $user,
                $quote,
                $request->payment_channel,
                $request->customer_notes,
                $request->boolean('accepts_marketing'),
            );
        } catch (DomainException $e) {
            return $this->sendError($e->getMessage(), [], 422);
        }

        return $this->sendResponse(
            new VtcRideResource($ride->load(self::RELATIONS)),
            $ride->payment_channel === 'cash'
                ? 'Votre réservation est prise en compte.'
                : 'Réservation enregistrée, procédez au paiement.'
        );
    }

    /**
     * Stripe Checkout for the amount still due on a card booking.
     *
     * @tags VTC
     *
     * @authenticated
     */
    public function checkout(Request $request, string $uuid): JsonResponse
    {
        $request->validate([
            'success_url' => 'required|url',
            'cancel_url' => 'required|url',
        ]);

        $ride = $this->ownRide($request, $uuid);

        if ($ride->isCancelled()) {
            return $this->sendError('Cette course a été annulée.', [], 422);
        }

        $amount = $ride->amountDue();
        if ($amount <= 0) {
            return $this->sendError('Cette course est déjà entièrement payée.', [], 422);
        }

        $this->initStripe();

        try {
            return DB::transaction(function () use ($request, $ride, $amount) {
                $session = CheckoutSession::create([
                    'payment_method_types' => ['card'],
                    'line_items' => [[
                        'price_data' => [
                            'currency' => 'eur',
                            'unit_amount' => (int) round($amount * 100),
                            'product_data' => [
                                'name' => 'Course VTC — '.$ride->booking_reference,
                                'description' => $ride->pickup_address.' → '.$ride->dropoff_address,
                            ],
                        ],
                        'quantity' => 1,
                    ]],
                    'mode' => 'payment',
                    'customer_email' => $request->user()->email,
                    'success_url' => $request->success_url
                        .(str_contains($request->success_url, '?') ? '&' : '?')
                        .'session_id={CHECKOUT_SESSION_ID}',
                    'cancel_url' => $request->cancel_url,
                    'metadata' => [
                        'vtc_ride_id' => $ride->id,
                        'vtc_ride_uuid' => $ride->uuid,
                        'user_id' => $request->user()->id,
                    ],
                ]);

                Payment::create([
                    'payable_type' => VtcRide::class,
                    'payable_id' => $ride->id,
                    'user_id' => $request->user()->id,
                    'amount' => $amount,
                    'currency' => 'eur',
                    'status' => 'pending',
                    'gateway' => 'stripe',
                    'metadata' => ['stripe_checkout_session_id' => $session->id, 'service' => 'vtc'],
                ]);

                return $this->sendResponse([
                    'checkout_url' => $session->url,
                    'session_id' => $session->id,
                ], 'Session de paiement créée avec succès.');
            });
        } catch (\Exception $e) {
            report($e);

            return $this->sendError('Échec de la création de la session de paiement.', [], 500);
        }
    }

    /**
     * Confirm a Checkout session after the Stripe redirect. Idempotent.
     *
     * @tags VTC
     *
     * @authenticated
     */
    public function verifyPayment(Request $request): JsonResponse
    {
        $request->validate(['session_id' => 'required|string']);

        $payment = Payment::where('payable_type', VtcRide::class)
            ->whereJsonContains('metadata->stripe_checkout_session_id', $request->session_id)
            ->first();

        if (! $payment || $payment->user_id !== $request->user()->id) {
            return $this->sendError('Session de paiement introuvable.', [], 404);
        }

        $this->initStripe();

        try {
            $session = CheckoutSession::retrieve($request->session_id);
        } catch (\Exception $e) {
            report($e);

            return $this->sendError('Échec de la vérification du paiement.', [], 500);
        }

        if ($session->payment_status !== 'paid') {
            return $this->sendError('Paiement non complété.', ['status' => $session->payment_status], 422);
        }

        DB::transaction(function () use ($payment) {
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->first();

            // Already applied. (A payment marked succeeded by the generic LCP
            // /payments/verify-checkout endpoint was never applied to the VTC
            // ride, which is then still pending_payment — apply it here.)
            if ($payment->status === 'succeeded' && $payment->payable->status !== 'pending_payment') {
                return;
            }

            $payment->update(['status' => 'succeeded', 'captured_at' => now()]);
            $this->bookingService->applyPayment($payment->payable, (float) $payment->amount);
        });

        $ride = VtcRide::with(self::RELATIONS)->findOrFail($payment->payable_id);

        return $this->sendResponse(new VtcRideResource($ride), 'Paiement confirmé, votre réservation est prise en compte.');
    }

    /**
     * What cancelling now would cost, and whether the client may do it himself.
     *
     * @tags VTC
     *
     * @authenticated
     */
    public function cancellationQuote(Request $request, string $uuid): JsonResponse
    {
        return $this->sendResponse(
            $this->cancellationPolicy->forClient($this->ownRide($request, $uuid)),
            'Conditions d\'annulation.'
        );
    }

    /**
     * Self-service cancellation: an unpaid booking, or an immediate ride
     * (free before a driver accepts and during the grace period, late fee
     * after). Scheduled rides go through request-cancellation.
     *
     * @tags VTC
     *
     * @authenticated
     */
    public function cancel(Request $request, string $uuid): JsonResponse
    {
        $request->validate(['reason' => 'nullable|string|max:1000']);
        $ride = $this->ownRide($request, $uuid);
        $quote = $this->cancellationPolicy->forClient($ride);

        if (! $quote['self_service']) {
            return $this->sendError(
                'Cette réservation est confirmée : faites une demande d\'annulation, elle sera traitée par notre équipe.',
                [],
                422
            );
        }

        $this->bookingService->cancel(
            $ride,
            'cancelled_by_client',
            $request->input('reason') ?: 'Annulée par le client',
            $request->user(),
            $quote['fee'],
        );

        if ($quote['fee'] > 0) {
            $this->notificationService->notifyAdmin('vtc_late_cancellation', 'Annulation VTC avec frais', [
                'Référence' => $ride->booking_reference,
                'Frais' => number_format($quote['fee'], 2, ',', ' ').' €',
                'Chauffeur' => $ride->driver?->user?->full_name ?? '—',
            ]);
        }

        return $this->sendResponse(new VtcRideResource($ride->fresh(self::RELATIONS)), 'Réservation annulée.');
    }

    /**
     * Ask for the cancellation of a confirmed booking; admin executes it
     * (same two-step flow as LCP).
     *
     * @tags VTC
     *
     * @authenticated
     */
    public function requestCancellation(Request $request, string $uuid): JsonResponse
    {
        $request->validate([
            'reason' => 'required|string|min:5|max:1000',
        ], [
            'reason.required' => 'Le motif de l\'annulation est obligatoire.',
        ]);

        $ride = $this->ownRide($request, $uuid);

        if ($ride->hasStarted() || $ride->isCancelled() || $ride->status === 'pending_payment') {
            return $this->sendError('Cette course ne peut plus faire l\'objet d\'une demande d\'annulation.', [], 422);
        }

        if ($ride->cancellation_requested_at) {
            return $this->sendError('Une demande d\'annulation est déjà en cours pour cette course.', [], 422);
        }

        $ride->update([
            'cancellation_requested_at' => now(),
            'cancellation_requested_by' => $request->user()->id,
            'cancellation_reason' => $request->reason,
        ]);

        $this->notificationService->notifyAdmin('vtc_cancellation_requested', 'Demande d\'annulation VTC', [
            'Référence' => $ride->booking_reference,
            'Client' => $request->user()->full_name.' ('.$request->user()->email.')',
            'Date de la course' => $ride->scheduled_at->format('d/m/Y à H:i'),
            'Motif' => $request->reason,
        ]);

        return $this->sendResponse(
            new VtcRideResource($ride->fresh(self::RELATIONS)),
            'Votre demande d\'annulation a été transmise à notre équipe.'
        );
    }

    private function ownRide(Request $request, string $uuid): VtcRide
    {
        return VtcRide::where('uuid', $uuid)
            ->where('customer_id', $request->user()->id)
            ->firstOrFail();
    }

    private function initStripe(): void
    {
        Stripe::setApiKey(config('services.stripe.sandbox')
            ? config('services.stripe.test_secret', config('services.stripe.secret'))
            : config('services.stripe.secret'));
    }
}
