<?php

namespace App\Http\Controllers\Api\Vtc;

use App\Http\Controllers\Api\BaseController;
use App\Http\Resources\VtcMarketplaceRideResource;
use App\Http\Resources\VtcRideResource;
use App\Http\Resources\VtcVehicleProfileResource;
use App\Models\VtcProviderProfile;
use App\Models\VtcRide;
use App\Services\FileStorageService;
use App\Services\NotificationService;
use App\Services\VtcAccountingService;
use App\Services\VtcCancellationPolicy;
use App\Services\VtcDispatchService;
use App\Services\VtcMarketplaceService;
use DomainException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

/**
 * The VTC driver's working space: session (vehicle, online), marketplace,
 * his rides and their execution (start / finish with photos).
 */
class VtcDriverController extends BaseController
{
    /** Photos at start and at finish: main shot + the four sides (spec §5.9). */
    public const PHOTO_SLOTS = ['main', 'front', 'rear', 'left', 'right'];

    private const RELATIONS = ['customer', 'category', 'vehicleBrand', 'driver.user', 'vehicle.vehicleModel.vehicleBrand'];

    public function __construct(
        private VtcMarketplaceService $marketplace,
        private NotificationService $notifications,
        private FileStorageService $files,
        private VtcDispatchService $dispatch,
        private VtcCancellationPolicy $cancellationPolicy,
        private VtcAccountingService $accounting,
    ) {}

    /**
     * Position ping while online (every 15–30 s from the browser). Used only
     * for dispatch and the approximate client map — not trip tracking.
     *
     * @tags VTC - Chauffeur
     *
     * @authenticated
     */
    public function location(Request $request): JsonResponse
    {
        $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
        ]);

        $provider = $this->provider($request);
        $provider->update([
            'current_latitude' => $request->latitude,
            'current_longitude' => $request->longitude,
            'location_updated_at' => now(),
        ]);

        return $this->sendResponse(['online' => $provider->is_online], 'Position enregistrée.');
    }

    /**
     * Immediate-ride offers waiting for this driver (polled every few seconds).
     *
     * @tags VTC - Chauffeur
     *
     * @authenticated
     */
    public function offers(Request $request): JsonResponse
    {
        $provider = $this->provider($request);

        return $this->sendResponse($this->dispatch->pendingFor($provider)->map(fn ($offer) => [
            'id' => $offer->uuid,
            'expires_at' => $offer->expires_at->toIso8601String(),
            'seconds_left' => (int) max(0, now()->diffInSeconds($offer->expires_at, false)),
            'distance_km' => (float) $offer->distance_km,
            'ride' => [
                'booking_reference' => $offer->ride->booking_reference,
                'pickup_address' => $offer->ride->pickup_address,
                'dropoff_address' => $offer->ride->dropoff_address,
                'estimated_distance_km' => (float) $offer->ride->estimated_distance_km,
                'estimated_duration_min' => $offer->ride->estimated_duration_min,
                'category' => $offer->ride->category?->name,
                'passenger_count' => $offer->ride->passenger_count,
                'payment_channel' => $offer->ride->payment_channel,
                'final_price' => (float) $offer->ride->final_price,
                'driver_earnings' => (float) $offer->ride->driver_earnings,
            ],
        ])->values(), 'Propositions en attente.');
    }

    /**
     * @tags VTC - Chauffeur
     *
     * @authenticated
     */
    public function acceptOffer(Request $request, string $uuid): JsonResponse
    {
        try {
            $ride = $this->dispatch->accept($request->user(), $uuid);
        } catch (DomainException $e) {
            return $this->sendError($e->getMessage(), [], 409);
        }

        return $this->sendResponse(new VtcRideResource($ride->load(self::RELATIONS)), 'Course acceptée. Rendez-vous au point de prise en charge.');
    }

    /**
     * @tags VTC - Chauffeur
     *
     * @authenticated
     */
    public function declineOffer(Request $request, string $uuid): JsonResponse
    {
        try {
            $this->dispatch->decline($request->user(), $uuid);
        } catch (DomainException $e) {
            return $this->sendError($e->getMessage(), [], 409);
        }

        return $this->sendResponse(null, 'Proposition refusée.');
    }

    /**
     * Client absent after the waiting time: the ride ends as a no-show and
     * the minimum fare is due (vtc_spec.md §6.4).
     *
     * @tags VTC - Chauffeur
     *
     * @authenticated
     */
    public function noShow(Request $request, string $uuid): JsonResponse
    {
        $request->validate([
            'latitude' => 'nullable|required_with:longitude|numeric|between:-90,90',
            'longitude' => 'nullable|required_with:latitude|numeric|between:-180,180',
            'photo' => 'nullable|image|max:8192',
            'comment' => 'nullable|string|max:1000',
        ]);

        $ride = $this->ownRide($request, $uuid);

        // Proof of presence (vtc_spec.md §6.4): a photo and/or the driver's position.
        if (! $request->hasFile('photo') && ! $request->filled('latitude')) {
            return $this->sendError('Joignez une preuve de votre présence : une photo ou votre position.', [], 422);
        }

        $wait = $this->cancellationPolicy->noShowWaitMinutes($ride);

        if ($ride->status !== 'arrived' || ! $ride->arrived_at) {
            return $this->sendError('Signalez d\'abord votre arrivée au point de prise en charge.', [], 422);
        }
        if ($ride->arrived_at->gt(now()->subMinutes($wait))) {
            $left = (int) ceil(now()->diffInMinutes($ride->arrived_at->copy()->addMinutes($wait), false));

            return $this->sendError("Attendez encore {$left} min avant de déclarer le client absent ({$wait} min d'attente).", [], 422);
        }

        $fee = $this->cancellationPolicy->noShowFee($ride);
        $where = $request->filled('latitude') ? " (position {$request->latitude}, {$request->longitude})" : '';

        if ($request->hasFile('photo')) {
            $this->files->uploadFile($request->file('photo'), $ride, 'vtc_ride_no_show', ['slot' => 'proof']);
        }

        $ride->transitionTo('no_show', 'Client absent après '.$wait.' min d\'attente'.$where.($request->comment ? ' — '.$request->comment : ''), $request->user(), [
            'cancelled_at' => now(),
            'cancellation_reason' => 'Client absent',
            'cancellation_fee' => $fee,
        ]);
        $this->accounting->recordFee($ride->fresh(), 'no_show_fee', $fee);

        $this->notifyClient($ride, 'Client absent', "Votre chauffeur vous a attendu {$wait} minutes au point de prise en charge. Des frais de ".number_format($fee, 2, ',', ' ').' € s\'appliquent.');
        $this->notifications->notifyAdmin('vtc_no_show', 'Client absent (VTC)', [
            'Référence' => $ride->booking_reference,
            'Chauffeur' => $request->user()->full_name,
            'Frais' => number_format($fee, 2, ',', ' ').' €',
        ]);

        return $this->sendResponse(new VtcRideResource($ride->fresh(self::RELATIONS)), 'Absence du client enregistrée.');
    }

    /**
     * Session: chosen vehicle, online flag, and the vehicles he may choose.
     *
     * @tags VTC - Chauffeur
     *
     * @authenticated
     */
    public function session(Request $request): JsonResponse
    {
        $provider = $this->provider($request);

        return $this->sendResponse($this->sessionPayload($provider), 'Session chauffeur VTC.');
    }

    /**
     * Choose the vehicle of the day and / or go online or "hors service".
     *
     * @tags VTC - Chauffeur
     *
     * @authenticated
     */
    public function updateSession(Request $request): JsonResponse
    {
        $request->validate([
            'vehicle_id' => 'sometimes|nullable|string',
            'online' => 'sometimes|boolean',
        ]);

        $provider = $this->provider($request);

        if ($request->has('vehicle_id')) {
            $vehicle = $request->vehicle_id
                ? $this->marketplace->vehiclesFor($provider)->firstWhere('uuid', $request->vehicle_id)
                : null;
            if ($request->vehicle_id && ! $vehicle) {
                return $this->sendError('Ce véhicule n\'est pas validé pour le service VTC.', [], 422);
            }
            $provider->update(['selected_vtc_vehicle_profile_id' => $vehicle?->id]);
        }

        if ($request->has('online')) {
            if ($request->boolean('online')) {
                $selected = $provider->fresh()->selectedVehicle;
                if (! $selected) {
                    return $this->sendError('Choisissez votre véhicule avant de passer en ligne.', [], 422);
                }
                // The vehicle may have lost its validation since it was chosen.
                if (! $this->marketplace->vehiclesFor($provider)->contains('id', $selected->id)) {
                    return $this->sendError('Votre véhicule n\'est plus validé pour le service VTC. Choisissez un autre véhicule.', [], 422);
                }
            }
            $provider->update([
                'is_online' => $request->boolean('online'),
                'online_at' => $request->boolean('online') ? now() : null,
            ]);
        }

        return $this->sendResponse($this->sessionPayload($provider->fresh()), $provider->fresh()->is_online ? 'Vous êtes en ligne.' : 'Session mise à jour.');
    }

    /**
     * Scheduled rides offered to this driver.
     *
     * @tags VTC - Chauffeur
     *
     * @authenticated
     */
    public function marketplace(Request $request): JsonResponse
    {
        $provider = $this->provider($request)->load('selectedVehicle.vehicle.vehicleModel', 'selectedVehicle.categories');

        return $this->sendResponse(
            VtcMarketplaceRideResource::collection($this->marketplace->offersFor($provider)),
            'Courses disponibles.'
        );
    }

    /**
     * "Je confirme vouloir prendre cette course".
     *
     * @tags VTC - Chauffeur
     *
     * @authenticated
     */
    public function claim(Request $request, string $uuid): JsonResponse
    {
        try {
            $ride = $this->marketplace->claim($request->user(), $uuid);
        } catch (DomainException $e) {
            return $this->sendError($e->getMessage(), [], 409);
        }

        return $this->sendResponse(
            new VtcRideResource($ride->fresh(self::RELATIONS)),
            'Félicitations, la course vous est attribuée.'
        );
    }

    /**
     * The driver's own VTC rides. `scope`: upcoming (default) | history.
     *
     * @tags VTC - Chauffeur
     *
     * @authenticated
     */
    public function rides(Request $request): AnonymousResourceCollection
    {
        $provider = $this->provider($request, mustBeActive: false);

        $query = VtcRide::with(self::RELATIONS)->where('driver_id', $provider->driver_profile_id);

        $request->input('scope') === 'history'
            ? $query->history()->orderByDesc('scheduled_at')
            : $query->whereIn('status', [...VtcRide::DRIVER_ASSIGNED_STATUSES, 'in_progress'])->orderBy('scheduled_at');

        return VtcRideResource::collection($query->paginate($request->input('per_page', 20)));
    }

    /**
     * Désistement — the ride goes back online for other drivers.
     *
     * @tags VTC - Chauffeur
     *
     * @authenticated
     */
    public function withdraw(Request $request, string $uuid): JsonResponse
    {
        $request->validate(['reason' => 'required|string|min:5|max:1000'], ['reason.required' => 'Le motif du désistement est obligatoire.']);
        $ride = $this->ownRide($request, $uuid);

        try {
            $this->marketplace->withdraw($ride, $request->user(), $request->reason);
        } catch (DomainException $e) {
            return $this->sendError($e->getMessage(), [], 422);
        }

        // An immediate ride is offered to the next driver at once.
        $this->dispatch->start($ride->fresh());

        return $this->sendResponse(null, 'Vous vous êtes désisté de la course.');
    }

    /**
     * @tags VTC - Chauffeur
     *
     * @authenticated
     */
    public function enRoute(Request $request, string $uuid): JsonResponse
    {
        $ride = $this->ownRide($request, $uuid);
        if ($ride->status !== 'assigned') {
            return $this->sendError('Action impossible à ce stade de la course.', [], 422);
        }

        $ride->transitionTo('driver_en_route', 'Chauffeur en route', $request->user());
        $this->notifyClient($ride, 'Votre chauffeur est en route', "Votre chauffeur est en route pour la course {$ride->booking_reference}.");

        return $this->sendResponse(new VtcRideResource($ride->fresh(self::RELATIONS)), 'Statut mis à jour.');
    }

    /**
     * @tags VTC - Chauffeur
     *
     * @authenticated
     */
    public function arrived(Request $request, string $uuid): JsonResponse
    {
        $ride = $this->ownRide($request, $uuid);
        if (! in_array($ride->status, ['assigned', 'driver_en_route'], true)) {
            return $this->sendError('Action impossible à ce stade de la course.', [], 422);
        }

        $ride->transitionTo('arrived', 'Chauffeur sur place', $request->user(), ['arrived_at' => now()]);
        $this->notifyClient($ride, 'Votre chauffeur est arrivé', "Votre chauffeur vous attend au point de prise en charge ({$ride->booking_reference}).");

        return $this->sendResponse(new VtcRideResource($ride->fresh(self::RELATIONS)), 'Statut mis à jour.');
    }

    /**
     * Start: the five photos and a condition comment are mandatory (spec §5.9).
     *
     * @tags VTC - Chauffeur
     *
     * @authenticated
     */
    public function start(Request $request, string $uuid): JsonResponse
    {
        $request->validate($this->photoRules() + ['comment' => 'required|string|max:2000']);
        $ride = $this->ownRide($request, $uuid);

        if (! in_array($ride->status, VtcRide::DRIVER_ASSIGNED_STATUSES, true)) {
            return $this->sendError('Cette course ne peut pas être démarrée.', [], 422);
        }
        if ($ride->scheduled_at->gt(now()->addHours(2))) {
            return $this->sendError('Une course ne peut être démarrée qu\'à l\'approche de l\'heure de prise en charge.', [], 422);
        }

        DB::transaction(function () use ($request, $ride) {
            $this->storePhotos($request, $ride, 'vtc_ride_start');
            $ride->transitionTo('in_progress', 'Course démarrée', $request->user(), [
                'started_at' => now(),
                'start_comment' => $request->comment,
            ]);
        });

        $this->notifyClient($ride, 'Course démarrée', "Votre course {$ride->booking_reference} a démarré. Bon trajet !");

        return $this->sendResponse(new VtcRideResource($ride->fresh(self::RELATIONS)), 'Course démarrée. Bonne route !');
    }

    /**
     * Finish: the same five photos and a comment.
     *
     * @tags VTC - Chauffeur
     *
     * @authenticated
     */
    public function complete(Request $request, string $uuid): JsonResponse
    {
        $request->validate($this->photoRules() + ['comment' => 'required|string|max:2000']);
        $ride = $this->ownRide($request, $uuid);

        if ($ride->status !== 'in_progress') {
            return $this->sendError('Seule une course en cours peut être terminée.', [], 422);
        }

        DB::transaction(function () use ($request, $ride) {
            $this->storePhotos($request, $ride, 'vtc_ride_end');
            $ride->transitionTo('completed', 'Course terminée', $request->user(), [
                'completed_at' => now(),
                'end_comment' => $request->comment,
            ]);
            $this->accounting->recordCompletion($ride->fresh());
        });

        $this->notifyClient($ride, 'Course terminée', "Votre course {$ride->booking_reference} est terminée. Merci de votre confiance !");
        $this->notifications->notifyAdmin('vtc_ride_completed', 'Course VTC terminée', [
            'Référence' => $ride->booking_reference,
            'Chauffeur' => $request->user()->full_name,
            'Paiement' => $ride->payment_channel === 'cash' ? 'Espèces (encaissé par le chauffeur)' : 'Carte',
            'Montant' => number_format((float) $ride->final_price, 2, ',', ' ').' €',
        ]);

        return $this->sendResponse(new VtcRideResource($ride->fresh(self::RELATIONS)), 'Course terminée.');
    }

    /**
     * Ask for a locked mise à disposition (spec: request with its reference).
     *
     * @tags VTC - Chauffeur
     *
     * @authenticated
     */
    public function requestMad(Request $request, string $uuid): JsonResponse
    {
        $request->validate(['message' => 'nullable|string|max:1000']);
        $provider = $this->provider($request);
        $ride = VtcRide::with('madRequest')->where('uuid', $uuid)->firstOrFail();

        try {
            app(\App\Services\VtcMadService::class)->driverRequest($ride, $provider, $request->message);
        } catch (DomainException $e) {
            return $this->sendError($e->getMessage(), [], 422);
        }

        return $this->sendResponse(null, "Demande envoyée pour la course {$ride->booking_reference}. Notre équipe vous recontacte.");
    }

    /**
     * File a claim on one of his rides: unpaid cash, damage, behaviour…
     *
     * @tags VTC - Chauffeur
     *
     * @authenticated
     */
    public function storeClaim(Request $request, string $uuid): JsonResponse
    {
        $request->validate([
            'type' => 'required|in:unpaid_cash,damage,behaviour,other',
            'description' => 'required|string|min:10|max:5000',
            'amount_claimed' => 'nullable|numeric|min:0|max:100000',
            'photos' => 'nullable|array|max:5',
            'photos.*' => 'image|max:8192',
        ]);

        $provider = $this->provider($request, mustBeActive: false);
        $ride = $this->ownRide($request, $uuid);

        if (! $ride->isFinished() || ($ride->completed_at ?? $ride->cancelled_at)?->lt(now()->subDays(30))) {
            return $this->sendError('Une réclamation porte sur une course terminée depuis moins de 30 jours.', [], 422);
        }

        $claim = DB::transaction(function () use ($request, $ride, $provider) {
            $claim = \App\Models\VtcDriverClaim::create([
                'vtc_ride_id' => $ride->id,
                'vtc_provider_profile_id' => $provider->id,
                'type' => $request->type,
                'description' => $request->description,
                'amount_claimed' => $request->amount_claimed,
            ]);

            foreach ($request->file('photos', []) as $photo) {
                $this->files->uploadFile($photo, $claim, 'vtc_claim');
            }

            return $claim->refresh();
        });

        $this->notifications->notifyAdmin('vtc_driver_claim', 'Réclamation d\'un chauffeur VTC', [
            'Course' => $ride->booking_reference,
            'Chauffeur' => $request->user()->full_name,
            'Motif' => \App\Models\VtcDriverClaim::TYPE_LABELS[$claim->type],
            'Montant demandé' => $claim->amount_claimed !== null ? number_format((float) $claim->amount_claimed, 2, ',', ' ').' €' : '—',
        ]);

        return $this->sendResponse(['id' => $claim->uuid, 'status' => $claim->status], 'Réclamation envoyée.');
    }

    /**
     * @tags VTC - Chauffeur
     *
     * @authenticated
     */
    public function claims(Request $request): JsonResponse
    {
        $provider = $this->provider($request, mustBeActive: false);

        return $this->sendResponse(
            \App\Models\VtcDriverClaim::with('ride')->where('vtc_provider_profile_id', $provider->id)->latest()->get()->map(fn ($c) => [
                'id' => $c->uuid,
                'ride_reference' => $c->ride?->booking_reference,
                'type' => $c->type,
                'type_label' => \App\Models\VtcDriverClaim::TYPE_LABELS[$c->type],
                'description' => $c->description,
                'amount_claimed' => $c->amount_claimed !== null ? (float) $c->amount_claimed : null,
                'status' => $c->status,
                'amount_granted' => $c->amount_granted !== null ? (float) $c->amount_granted : null,
                'admin_response' => $c->admin_response,
                'created_at' => $c->created_at?->toIso8601String(),
            ]),
            'Réclamations.'
        );
    }

    /**
     * One account for both services, with LCP and VTC shown apart
     * (decision Q9).
     *
     * @tags VTC - Chauffeur
     *
     * @authenticated
     */
    public function earnings(Request $request): JsonResponse
    {
        $provider = $this->provider($request, mustBeActive: false);
        $driver = $provider->driverProfile;
        $ledger = app(\App\Services\DriverLedgerService::class);

        $entries = $driver->ledgerEntries()->confirmed()->where('service_line', 'vtc')
            ->latest('occurred_at')->limit(50)->get()
            ->map(fn ($e) => [
                'type' => $e->type,
                'amount' => (float) $e->amount,
                'notes' => $e->notes,
                'occurred_at' => $e->occurred_at?->toIso8601String(),
            ]);

        return $this->sendResponse([
            'lcp' => $ledger->summaryFor($driver, 'lcp'),
            'vtc' => $ledger->summaryFor($driver, 'vtc'),
            'total' => $ledger->summaryFor($driver),
            'settles_with_company' => $driver->settlesWithCompany(),
            'vtc_entries' => $entries,
        ], 'Revenus.');
    }

    private function sessionPayload(VtcProviderProfile $provider): array
    {
        return [
            'provider_id' => $provider->uuid,
            'status' => $provider->status,
            'is_online' => $provider->is_online,
            'categories' => $provider->categories->map(fn ($c) => ['id' => $c->uuid, 'name' => $c->name])->values(),
            'selected_vehicle_id' => $provider->selectedVehicle?->uuid,
            'vehicles' => VtcVehicleProfileResource::collection($this->marketplace->vehiclesFor($provider)),
        ];
    }

    private function storePhotos(Request $request, VtcRide $ride, string $collection): void
    {
        foreach (self::PHOTO_SLOTS as $slot) {
            $this->files->uploadFile($request->file("photos.{$slot}"), $ride, $collection, ['slot' => $slot]);
        }
    }

    private function photoRules(): array
    {
        $rules = ['photos' => 'required|array'];
        foreach (self::PHOTO_SLOTS as $slot) {
            $rules["photos.{$slot}"] = 'required|image|max:8192';
        }

        return $rules;
    }

    private function notifyClient(VtcRide $ride, string $title, string $message): void
    {
        if ($ride->customer) {
            $this->notifications->sendVtcInApp($ride->customer, $title, $message, $ride);
        }
    }

    /**
     * @throws HttpResponseException
     */
    private function provider(Request $request, bool $mustBeActive = true): VtcProviderProfile
    {
        try {
            return $this->marketplace->driverProvider($request->user());
        } catch (DomainException $e) {
            if (! $mustBeActive) {
                $provider = app(\App\Services\VtcProviderService::class)->providerFor($request->user());
                if ($provider?->driver_profile_id) {
                    return $provider;
                }
            }
            throw new HttpResponseException($this->sendError($e->getMessage(), [], 403));
        }
    }

    private function ownRide(Request $request, string $uuid): VtcRide
    {
        $driver = $request->user()->driverProfile;

        return VtcRide::with(['customer', 'driver.user'])
            ->where('uuid', $uuid)
            ->where('driver_id', $driver?->id ?? 0)
            ->firstOrFail();
    }
}
