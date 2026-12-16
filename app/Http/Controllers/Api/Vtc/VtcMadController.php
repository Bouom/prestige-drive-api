<?php

namespace App\Http\Controllers\Api\Vtc;

use App\Http\Controllers\Api\BaseController;
use App\Http\Resources\VtcMadRequestResource;
use App\Http\Resources\VtcRideResource;
use App\Models\VtcMadRequest;
use App\Services\VtcMadService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Client side of mise à disposition (vtc_spec.md §4.6).
 */
class VtcMadController extends BaseController
{
    public function __construct(private VtcMadService $mad) {}

    /**
     * Request a mise à disposition — no account needed.
     *
     * @tags VTC - Mise à disposition
     *
     * @unauthenticated
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'contact_name' => 'required|string|max:150',
            'email' => 'required|email|max:255',
            'phone' => ['required', 'string', 'max:30', 'regex:/^\+?[0-9 .\-()]+$/'],
            'vtc_category_id' => 'required|string|exists:vtc_categories,uuid',
            'start_address' => 'required|string|max:500',
            'start_latitude' => 'required|numeric|between:-90,90',
            'start_longitude' => 'required|numeric|between:-180,180',
            'start_at' => 'required|date|after:now',
            'end_at' => 'nullable|date|after:start_at',
            'passenger_count' => 'required|integer|min:1|max:20',
            'details' => 'nullable|string|max:5000',
            'stops' => 'required|array|min:1|max:20',
            'stops.*.address' => 'required|string|max:500',
            'stops.*.latitude' => 'nullable|numeric|between:-90,90',
            'stops.*.longitude' => 'nullable|numeric|between:-180,180',
            'stops.*.purpose' => 'required|string|max:255',
            'stops.*.duration_minutes' => 'nullable|integer|min:0|max:43200',
            'stops.*.departure_at' => 'nullable|date',
        ], [
            'stops.required' => 'Ajoutez au moins une étape (la dernière est l\'arrivée).',
            'stops.*.purpose.required' => 'Chaque étape doit être détaillée (réunion, visite…).',
        ]);

        $data['vtc_category_id'] = \App\Models\VtcCategory::where('uuid', $data['vtc_category_id'])->value('id');

        try {
            $mad = $this->mad->create($data, auth('api')->user());
        } catch (DomainException $e) {
            return $this->sendError($e->getMessage(), [], 422);
        }

        return $this->sendResponse(
            new VtcMadRequestResource($mad->load(['category', 'stops', 'ride'])),
            'Demande envoyée. Nous revenons vers vous avec un devis.'
        );
    }

    /**
     * @tags VTC - Mise à disposition
     *
     * @unauthenticated
     */
    public function show(string $uuid): JsonResponse
    {
        $mad = VtcMadRequest::with(['category', 'stops', 'ride'])->where('uuid', $uuid)->firstOrFail();

        $user = auth('api')->user();
        if ($mad->user_id && (! $user || ($user->id !== $mad->user_id && ! $user->isAdmin()))) {
            return $this->sendError('Accès non autorisé.', [], 403);
        }

        return $this->sendResponse(new VtcMadRequestResource($mad), 'Demande de mise à disposition.');
    }

    /**
     * @tags VTC - Mise à disposition
     *
     * @authenticated
     */
    public function mine(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();

        return VtcMadRequestResource::collection(
            VtcMadRequest::with(['category', 'stops', 'ride'])
                ->where(fn ($q) => $q->where('user_id', $user->id)->orWhere(fn ($g) => $g->whereNull('user_id')->where('email', $user->email)))
                ->latest()
                ->paginate($request->input('per_page', 15))
        );
    }

    /**
     * Accept the quote: creates the booking (card → pay through the usual
     * VTC checkout; cash → firm at once).
     *
     * @tags VTC - Mise à disposition
     *
     * @authenticated
     */
    public function accept(Request $request, string $uuid): JsonResponse
    {
        $request->validate(['payment_channel' => 'required|in:card,cash', 'accept_terms' => 'accepted']);
        $mad = VtcMadRequest::where('uuid', $uuid)->firstOrFail();

        // A guest request is claimed by the account using the same e-mail.
        if (! $mad->user_id && strcasecmp($mad->email, $request->user()->email) !== 0) {
            return $this->sendError('Connectez-vous avec l\'adresse e-mail utilisée pour la demande.', [], 403);
        }

        if (config('lcp.vtc.require_card_on_file') && ! $request->user()->paymentMethods()->exists()) {
            return $this->sendError(
                'Vous devez enregistrer une carte bancaire avant de réserver, même pour un paiement en espèces.',
                ['code' => 'card_required'],
                422
            );
        }

        try {
            $ride = $this->mad->accept($mad, $request->user(), $request->payment_channel);
        } catch (DomainException $e) {
            return $this->sendError($e->getMessage(), [], 422);
        }

        return $this->sendResponse(
            new VtcRideResource($ride->load(['customer', 'category', 'vehicleBrand', 'driver.user', 'vehicle.vehicleModel.vehicleBrand'])),
            $ride->payment_channel === 'cash' ? 'Mise à disposition réservée.' : 'Mise à disposition réservée, procédez au paiement.'
        );
    }

    /**
     * @tags VTC - Mise à disposition
     *
     * @authenticated
     */
    public function cancel(Request $request, string $uuid): JsonResponse
    {
        $mad = VtcMadRequest::where('uuid', $uuid)
            ->where(fn ($q) => $q->where('user_id', $request->user()->id)->orWhere('email', $request->user()->email))
            ->firstOrFail();

        if (! in_array($mad->status, ['new', 'quoted'], true)) {
            return $this->sendError('Cette demande ne peut plus être annulée ici.', [], 422);
        }

        $mad->update(['status' => 'cancelled']);

        return $this->sendResponse(new VtcMadRequestResource($mad->load(['category', 'stops', 'ride'])), 'Demande annulée.');
    }
}
