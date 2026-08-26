<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\PaymentMethodResource;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\StripeCustomerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Stripe\PaymentMethod as StripePaymentMethod;
use Stripe\Stripe;

class PaymentMethodController extends BaseController
{
    public function __construct(
        private StripeCustomerService $stripeCustomerService,
    ) {
        Stripe::setApiKey(config('services.stripe.secret'));
    }

    /**
     * Display a listing of payment methods.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $paymentMethods = PaymentMethod::where('user_id', $user->id)
            ->orderBy('is_default', 'desc')
            ->orderBy('created_at', 'desc')
            ->get();

        return $this->sendResponse(
            PaymentMethodResource::collection($paymentMethods),
            'Moyens de paiement récupérés avec succès.'
        );
    }

    /**
     * Store a newly created payment method.
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'payment_method_id' => 'required|string',
        ]);

        $user = $request->user();

        DB::beginTransaction();
        try {
            $stripePaymentMethod = StripePaymentMethod::retrieve($request->payment_method_id);

            if (! $stripePaymentMethod->customer) {
                // Creates the Stripe customer on first use — attaching to a
                // null customer used to fail silently here.
                $stripePaymentMethod->attach([
                    'customer' => $this->stripeCustomerService->customerIdFor($user),
                ]);
            }

            $paymentMethod = $this->persistPaymentMethod($user, $stripePaymentMethod);

            DB::commit();

            return $this->sendResponse(new PaymentMethodResource($paymentMethod), 'Moyen de paiement ajouté avec succès.');
        } catch (\Exception $e) {
            DB::rollBack();

            return $this->sendError('Échec de l\'ajout du moyen de paiement.', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Start a Stripe Checkout session that saves a card without charging it.
     *
     * The app never handles card details: the client is redirected to
     * Stripe, enters the card there, and comes back with a session id that
     * confirmSetupSession() exchanges for a stored payment method. This is
     * the same redirect pattern as paying for a ride, in 'setup' mode.
     *
     * @tags Payment Methods
     *
     * @authenticated
     */
    public function createSetupSession(Request $request): JsonResponse
    {
        $request->validate([
            'success_url' => 'required|url',
            'cancel_url' => 'required|url',
        ]);

        try {
            $session = \Stripe\Checkout\Session::create([
                'mode' => 'setup',
                'payment_method_types' => ['card'],
                'customer' => $this->stripeCustomerService->customerIdFor($request->user()),
                'success_url' => $request->success_url
                    .(str_contains($request->success_url, '?') ? '&' : '?')
                    .'setup_session_id={CHECKOUT_SESSION_ID}',
                'cancel_url' => $request->cancel_url,
                'metadata' => [
                    'user_id' => $request->user()->id,
                    'user_uuid' => $request->user()->uuid,
                ],
            ]);

            return $this->sendResponse([
                'session_id' => $session->id,
                'checkout_url' => $session->url,
            ], 'Session d\'enregistrement de carte créée.');
        } catch (\Exception $e) {
            return $this->sendError(
                'Impossible de démarrer l\'enregistrement de la carte.',
                ['error' => $e->getMessage()],
                500
            );
        }
    }

    /**
     * Store the card the client just registered through Checkout.
     *
     * Called when Stripe redirects back with the session id.
     *
     * @tags Payment Methods
     *
     * @authenticated
     */
    public function confirmSetupSession(Request $request): JsonResponse
    {
        $request->validate([
            'session_id' => 'required|string',
        ]);

        $user = $request->user();

        DB::beginTransaction();
        try {
            $session = \Stripe\Checkout\Session::retrieve([
                'id' => $request->session_id,
                'expand' => ['setup_intent'],
            ]);

            // The session belongs to whoever started it; never let one
            // client's session attach a card to another's account.
            if ((int) ($session->metadata->user_id ?? 0) !== $user->id) {
                DB::rollBack();

                return $this->sendError('Cette session ne vous appartient pas.', [], 403);
            }

            $setupIntent = $session->setup_intent;

            if (! $setupIntent || $setupIntent->status !== 'succeeded') {
                DB::rollBack();

                return $this->sendError("L'enregistrement de la carte n'a pas abouti.", [], 422);
            }

            $stripePaymentMethod = StripePaymentMethod::retrieve($setupIntent->payment_method);

            // Checkout already attached it to the customer, so this is
            // idempotent if the client reloads the return page.
            $existing = PaymentMethod::where('user_id', $user->id)
                ->where('gateway_payment_method_id', $stripePaymentMethod->id)
                ->first();

            if ($existing) {
                DB::commit();

                return $this->sendResponse(new PaymentMethodResource($existing), 'Carte déjà enregistrée.');
            }

            $paymentMethod = $this->persistPaymentMethod($user, $stripePaymentMethod);

            DB::commit();

            return $this->sendResponse(new PaymentMethodResource($paymentMethod), 'Carte enregistrée avec succès.');
        } catch (\Exception $e) {
            DB::rollBack();

            return $this->sendError(
                'Échec de l\'enregistrement de la carte.',
                ['error' => $e->getMessage()],
                500
            );
        }
    }

    /**
     * Store a Stripe payment method locally. The first card a user saves
     * becomes their default.
     */
    private function persistPaymentMethod(User $user, StripePaymentMethod $stripePaymentMethod): PaymentMethod
    {
        $isFirst = PaymentMethod::where('user_id', $user->id)->count() === 0;

        return PaymentMethod::create([
            'user_id' => $user->id,
            'gateway' => 'stripe',
            'gateway_payment_method_id' => $stripePaymentMethod->id,
            'type' => $stripePaymentMethod->type,
            'card_brand' => $stripePaymentMethod->card->brand ?? null,
            'card_last_four' => $stripePaymentMethod->card->last4 ?? null,
            'card_exp_month' => $stripePaymentMethod->card->exp_month ?? null,
            'card_exp_year' => $stripePaymentMethod->card->exp_year ?? null,
            'is_default' => $isFirst,
        ]);
    }

    /**
     * Update the specified payment method.
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $request->validate([
            'card_exp_month' => 'sometimes|integer|min:1|max:12',
            'card_exp_year' => 'sometimes|integer|min:'.date('Y'),
        ]);

        $paymentMethod = PaymentMethod::where('id', $id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        DB::beginTransaction();
        try {
            $stripePaymentMethod = StripePaymentMethod::retrieve($paymentMethod->gateway_payment_method_id);
            $stripePaymentMethod->update([
                'card' => [
                    'exp_month' => $request->card_exp_month ?? $paymentMethod->card_exp_month,
                    'exp_year' => $request->card_exp_year ?? $paymentMethod->card_exp_year,
                ],
            ]);

            $paymentMethod->update([
                'card_exp_month' => $request->card_exp_month ?? $paymentMethod->card_exp_month,
                'card_exp_year' => $request->card_exp_year ?? $paymentMethod->card_exp_year,
            ]);

            DB::commit();

            return $this->sendResponse(new PaymentMethodResource($paymentMethod), 'Moyen de paiement mis à jour avec succès.');
        } catch (\Exception $e) {
            DB::rollBack();

            return $this->sendError('Échec de la mise à jour du moyen de paiement.', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Remove the specified payment method.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $paymentMethod = PaymentMethod::where('id', $id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        DB::beginTransaction();
        try {
            $stripePaymentMethod = StripePaymentMethod::retrieve($paymentMethod->gateway_payment_method_id);
            $stripePaymentMethod->detach();

            if ($paymentMethod->is_default) {
                $newDefault = PaymentMethod::where('user_id', $request->user()->id)
                    ->where('id', '!=', $paymentMethod->id)
                    ->first();

                if ($newDefault) {
                    $newDefault->update(['is_default' => true]);
                }
            }

            $paymentMethod->delete();

            DB::commit();

            return $this->sendResponse([], 'Moyen de paiement supprimé avec succès.');
        } catch (\Exception $e) {
            DB::rollBack();

            return $this->sendError('Échec de la suppression du moyen de paiement.', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Set a payment method as default.
     */
    public function setDefault(Request $request, string $id): JsonResponse
    {
        $paymentMethod = PaymentMethod::where('id', $id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        DB::beginTransaction();
        try {
            PaymentMethod::where('user_id', $request->user()->id)
                ->update(['is_default' => false]);

            $paymentMethod->update(['is_default' => true]);

            DB::commit();

            return $this->sendResponse(new PaymentMethodResource($paymentMethod), 'Moyen de paiement par défaut mis à jour avec succès.');
        } catch (\Exception $e) {
            DB::rollBack();

            return $this->sendError('Échec de la définition du moyen de paiement par défaut.', ['error' => $e->getMessage()], 500);
        }
    }
}
