<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\Ride\AssignDriverRequest;
use App\Http\Requests\Ride\CancelRideRequest;
use App\Http\Requests\Ride\CollectPaymentRequest;
use App\Http\Requests\Ride\CompleteRideRequest;
use App\Http\Requests\Ride\QuoteRequest;
use App\Http\Requests\Ride\SetPaymentChannelRequest;
use App\Http\Requests\Ride\StartRideRequest;
use App\Http\Requests\Ride\StoreRideRequest;
use App\Http\Requests\Ride\UpdateRideRequest;
use App\Http\Resources\RideQuoteResource;
use App\Http\Resources\RideResource;
use App\Models\Company;
use App\Models\PromoCode;
use App\Models\Ride;
use App\Models\RideQuote;
use App\Models\User;
use App\Models\VehicleBrand;
use App\Models\VehicleModel;
use App\Services\DriverLedgerService;
use App\Services\DriverMatchingService;
use App\Services\FileStorageService;
use App\Services\LocationService;
use App\Services\NotificationService;
use App\Services\PricingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Str;

class RideController extends BaseController
{
    public function __construct(
        private PricingService $pricingService,
        private NotificationService $notificationService,
        private DriverMatchingService $driverMatchingService,
        private FileStorageService $fileStorageService,
        private DriverLedgerService $driverLedgerService,
        private LocationService $locationService,
    ) {}

    /**
     * Billable route for a journey, computed from the coordinates.
     *
     * Distance drives the price, so it is never taken from the request: a
     * client understating the distance would otherwise pay less. For a
     * round trip both legs are billable, which is also what
     * PricingService's >= 1400 km round-trip threshold assumes.
     *
     * @return array{distance_km: float, duration_minutes: int, source: string}
     */
    private function billableRoute(
        float $pickupLat,
        float $pickupLon,
        float $dropoffLat,
        float $dropoffLon,
        bool $isRoundTrip
    ): array {
        $route = $this->locationService->routeDistance(
            $pickupLat, $pickupLon, $dropoffLat, $dropoffLon
        );

        if ($isRoundTrip) {
            $route['distance_km'] = round($route['distance_km'] * 2, 2);
            $route['duration_minutes'] *= 2;
        }

        return $route;
    }

    /**
     * Get all rides (with filtering).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        $query = Ride::with([
            'customer', 'driver.user', 'driver.company', 'company', 'driverCompany',
            'vehicle.vehicleModel.vehicleBrand', 'tripType',
        ]);

        // Scope by the space the caller is browsing, not by who they are: a
        // chauffeur in "Espace Client" wants the rides he booked, not the
        // ones he drove.
        match ($this->resolveSpace($request, $user)) {
            // Admin sees every ride.
            'admin' => null,
            'driver' => $query->where('driver_id', $user->driverProfile->id),
            // A société's own space covers both sides: what it booked, and
            // what its drivers were assigned.
            'company' => $query->where(function ($q) use ($user) {
                $companyIds = $user->companies()->pluck('companies.id');
                $q->whereIn('company_id', $companyIds)
                    ->orWhereIn('driver_company_id', $companyIds);
            }),
            default => $query->where('customer_id', $user->id),
        };

        if ($request->has('status')) {
            $statuses = array_filter(array_map('trim', explode(',', $request->status)));
            $query->whereIn('status', $statuses);
        }

        if ($request->has('payment_status')) {
            $query->where('payment_status', $request->payment_status);
        }

        // Filter by société, saying which side of the ride it sat on:
        //   'booker'   — it paid for the ride
        //   'employer' — its driver took the ride
        //   'any'      — either (default)
        if ($request->filled('company_uuid')) {
            $companyId = Company::where('uuid', $request->company_uuid)->value('id');

            $query->where(fn ($q) => match ($request->input('company_role', 'any')) {
                'booker' => $q->where('company_id', $companyId),
                'employer' => $q->where('driver_company_id', $companyId),
                default => $q->where('company_id', $companyId)
                    ->orWhere('driver_company_id', $companyId),
            });
        }

        // "Prochaine course": a driver has been assigned, or the ride is fully paid —
        // and it hasn't finished or been cancelled yet.
        if ($request->boolean('upcoming')) {
            $query->whereNotIn('status', [
                'completed', 'cancelled_by_customer', 'cancelled_by_driver', 'cancelled_by_admin', 'no_show',
            ])->where(function ($q) {
                $q->whereNotNull('driver_id')->orWhere('payment_status', 'paid');
            });
        }

        // "Historique": rides that have already been completed.
        if ($request->boolean('history')) {
            $query->where('status', 'completed');
        }

        // Admin: rides with a pending cancellation request awaiting a decision.
        if ($request->boolean('cancellation_requested')) {
            $query->whereNotNull('cancellation_requested_at')->whereNull('cancelled_at');
        }

        // Driver's "Paiement en attente" / admin's payout queue: completed rides
        // with an assigned driver who hasn't been paid out yet.
        if ($request->boolean('pending_payout')) {
            $query->where('status', 'completed')
                ->whereNotNull('driver_id')
                ->whereNull('driver_paid_at');
        }

        if ($request->has('from_date')) {
            $query->where('scheduled_at', '>=', $request->from_date);
        }

        if ($request->has('to_date')) {
            $query->where('scheduled_at', '<=', $request->to_date);
        }

        $query->orderBy('scheduled_at', 'desc');

        $rides = $query->paginate(15);

        return RideResource::collection($rides);
    }

    /**
     * Get a quote for a ride (price simulation).
     */
    public function quote(QuoteRequest $request): JsonResponse
    {
        // Resolve vehicle brand: use provided ID or find-or-create by name
        $vehicleBrandId = $request->vehicle_brand_id;
        if (! $vehicleBrandId && $request->vehicle_brand_name) {
            $brand = VehicleBrand::firstOrCreate(
                ['name' => $request->vehicle_brand_name],
                ['slug' => Str::slug($request->vehicle_brand_name), 'is_active' => true]
            );
            $vehicleBrandId = $brand->id;
        }

        // Resolve vehicle model: use provided ID or find-or-create by name under the brand
        $vehicleModelId = $request->vehicle_model_id;
        if (! $vehicleModelId && $request->vehicle_model_name && $vehicleBrandId) {
            $model = VehicleModel::firstOrCreate(
                ['vehicle_brand_id' => $vehicleBrandId, 'name' => $request->vehicle_model_name],
                ['slug' => Str::slug($request->vehicle_model_name), 'is_active' => true]
            );
            $vehicleModelId = $model->id;
        }

        // Distance is derived from the coordinates, never taken from the
        // request: it is what the price is built on.
        $route = $this->billableRoute(
            (float) $request->pickup_latitude,
            (float) $request->pickup_longitude,
            (float) $request->dropoff_latitude,
            (float) $request->dropoff_longitude,
            $request->boolean('is_round_trip'),
        );

        $pricing = $this->pricingService->calculate(
            distanceKm: $route['distance_km'],
            isRoundTrip: $request->boolean('is_round_trip'),
            tripTypeId: $request->trip_type_id,
            options: $request->only('discount_code', 'customer_type'),
            user: auth('api')->user(),
        );

        $quote = RideQuote::create([
            'user_id' => auth('api')->id(),
            'pickup_address' => $request->pickup_address,
            'pickup_latitude' => $request->pickup_latitude,
            'pickup_longitude' => $request->pickup_longitude,
            'dropoff_address' => $request->dropoff_address,
            'dropoff_latitude' => $request->dropoff_latitude,
            'dropoff_longitude' => $request->dropoff_longitude,
            'trip_type_id' => $request->trip_type_id,
            'trip_purpose' => $request->trip_purpose ?? 'personal',
            'is_round_trip' => $request->boolean('is_round_trip'),
            'passenger_count' => $request->passenger_count ?? 1,
            'vehicle_brand_id' => $vehicleBrandId,
            'vehicle_model_id' => $vehicleModelId,
            'scheduled_at' => $request->scheduled_at,
            'return_scheduled_at' => $request->return_scheduled_at,
            'estimated_distance_km' => $route['distance_km'],
            'estimated_duration_min' => $route['duration_minutes'],
            'estimated_price' => $pricing['final_total'],
            'discount_code' => $request->discount_code,
            'discount_amount' => $pricing['total_discounts'],
            'customer_type' => $request->customer_type,
            'guest_token' => $request->input('guest_token'),
            'guest_email' => ! auth('api')->id() ? $request->input('guest_email') : null,
            'session_id' => session()->getId(),
            'ip_address' => $request->ip(),
            'expires_at' => now()->addHours(24),
        ]);

        $customer = auth('api')->user();
        $this->notificationService->notifyAdmin(
            'ride_simulation',
            'Nouvelle simulation de course',
            [
                'Client' => $customer ? $customer->full_name.' ('.$customer->email.')' : ($request->input('guest_email') ?: 'Invité'),
                'Départ' => $quote->pickup_address,
                'Arrivée' => $quote->dropoff_address,
                'Prix estimé' => number_format($pricing['final_total'], 2).' €',
            ]
        );

        $quote->load(['user', 'tripType', 'vehicleBrand', 'vehicleModel']);
        $this->notificationService->sendSimulationCreatedNotification($quote, $pricing);

        return $this->sendResponse(
            new RideQuoteResource($quote, $pricing),
            'Devis généré avec succès.'
        );
    }

    /**
     * Update an existing quote (re-simulate with new parameters).
     */
    public function updateQuote(QuoteRequest $request, int $id): JsonResponse
    {
        $quote = RideQuote::findOrFail($id);

        // Resolve vehicle brand
        $vehicleBrandId = $request->vehicle_brand_id;
        if (! $vehicleBrandId && $request->vehicle_brand_name) {
            $brand = VehicleBrand::firstOrCreate(
                ['name' => $request->vehicle_brand_name],
                ['slug' => Str::slug($request->vehicle_brand_name), 'is_active' => true]
            );
            $vehicleBrandId = $brand->id;
        }

        // Resolve vehicle model
        $vehicleModelId = $request->vehicle_model_id;
        if (! $vehicleModelId && $request->vehicle_model_name && $vehicleBrandId) {
            $model = VehicleModel::firstOrCreate(
                ['vehicle_brand_id' => $vehicleBrandId, 'name' => $request->vehicle_model_name],
                ['slug' => Str::slug($request->vehicle_model_name), 'is_active' => true]
            );
            $vehicleModelId = $model->id;
        }

        // Same rule as quote(): the server measures the journey.
        $route = $this->billableRoute(
            (float) $request->pickup_latitude,
            (float) $request->pickup_longitude,
            (float) $request->dropoff_latitude,
            (float) $request->dropoff_longitude,
            $request->boolean('is_round_trip'),
        );

        $pricing = $this->pricingService->calculate(
            distanceKm: $route['distance_km'],
            isRoundTrip: $request->boolean('is_round_trip'),
            tripTypeId: $request->trip_type_id,
            options: $request->only('discount_code', 'customer_type'),
            user: auth('api')->user(),
        );

        $quote->update([
            'user_id' => auth('api')->id() ?? $quote->user_id,
            'pickup_address' => $request->pickup_address,
            'pickup_latitude' => $request->pickup_latitude,
            'pickup_longitude' => $request->pickup_longitude,
            'dropoff_address' => $request->dropoff_address,
            'dropoff_latitude' => $request->dropoff_latitude,
            'dropoff_longitude' => $request->dropoff_longitude,
            'trip_type_id' => $request->trip_type_id,
            'trip_purpose' => $request->trip_purpose ?? 'personal',
            'is_round_trip' => $request->boolean('is_round_trip'),
            'passenger_count' => $request->passenger_count ?? 1,
            'vehicle_brand_id' => $vehicleBrandId,
            'vehicle_model_id' => $vehicleModelId,
            'scheduled_at' => $request->scheduled_at,
            'return_scheduled_at' => $request->return_scheduled_at,
            'estimated_distance_km' => $route['distance_km'],
            'estimated_duration_min' => $route['duration_minutes'],
            'estimated_price' => $pricing['final_total'],
            'discount_code' => $request->discount_code,
            'discount_amount' => $pricing['total_discounts'],
            'customer_type' => $request->customer_type,
            'expires_at' => now()->addHours(24),
        ]);

        $quote = $quote->fresh(['user', 'tripType', 'vehicleBrand', 'vehicleModel']);
        $this->notificationService->sendSimulationCreatedNotification($quote, $pricing);

        return $this->sendResponse(
            new RideQuoteResource($quote, $pricing),
            'Simulation mise à jour avec succès.'
        );
    }

    /**
     * Get the authenticated user's ride quotes (simulations).
     */
    public function myQuotes(Request $request): AnonymousResourceCollection
    {
        $quotes = RideQuote::where('user_id', $request->user()->id)
            ->whereNull('converted_to_ride_id')
            ->with(['tripType', 'vehicleBrand', 'vehicleModel'])
            ->orderByDesc('created_at')
            ->paginate(15);

        return RideQuoteResource::collection($quotes);
    }

    /**
     * Create a new ride booking.
     */
    public function store(StoreRideRequest $request): JsonResponse
    {
        // A card on file is required for every booking, whether it is paid
        // now, later, or in cash: Stripe covers supplementary charges and
        // anything left unpaid against it.
        //
        // Gated: with no card-management screen in the frontend this would
        // block every booking outright.
        if (config('lcp.features.require_card_on_file') && ! $request->user()->paymentMethods()->exists()) {
            return $this->sendError(
                'Vous devez enregistrer une carte bancaire avant de réserver une course.',
                [],
                422
            );
        }

        // Price and every input that feeds it come from the server, never
        // from the request body.
        try {
            [$quote, $pricing, $trip] = $this->resolveBookingPrice($request);
        } catch (\DomainException $e) {
            return $this->sendError($e->getMessage(), [], 422);
        }

        $finalPrice = (float) $pricing['final_total'];

        // The deposit is a share of the server-derived total.
        if ($request->payment_type === 'advance') {
            $minPercent = (float) config('lcp.payment.advance_min_percent', 10);
            $maxPercent = (float) config('lcp.payment.advance_max_percent', 90);
            $min = round($finalPrice * $minPercent / 100, 2);
            $max = round($finalPrice * $maxPercent / 100, 2);

            if ((float) $request->advance_amount < $min || (float) $request->advance_amount > $max) {
                return $this->sendError(
                    "Le montant de l'acompte doit être compris entre {$min} € et {$max} €.",
                    [],
                    422
                );
            }
        }

        // A société books as itself, never as a private client, so the ride
        // belongs to the company from the moment it is created. This is what
        // Espace Société lists on.
        $companyId = $request->user()->isCompany()
            ? $request->user()->companies()->value('companies.id')
            : null;

        $ride = Ride::create([
            'customer_id' => $request->user()->id,
            'company_id' => $companyId,

            // Route and trip parameters: taken from the quote when there is
            // one, so the ride can never describe a different journey from
            // the one that was priced.
            'trip_type_id' => $trip['trip_type_id'],
            'pickup_address' => $trip['pickup_address'],
            'pickup_latitude' => $trip['pickup_latitude'],
            'pickup_longitude' => $trip['pickup_longitude'],
            'dropoff_address' => $trip['dropoff_address'],
            'dropoff_latitude' => $trip['dropoff_latitude'],
            'dropoff_longitude' => $trip['dropoff_longitude'],
            'estimated_distance_km' => $trip['estimated_distance_km'],
            'estimated_duration_min' => $trip['estimated_duration_min'],
            'is_round_trip' => $trip['is_round_trip'],
            'scheduled_at' => $trip['scheduled_at'],
            'return_scheduled_at' => $trip['return_scheduled_at'],

            // Non-pricing details stay with the request.
            'passenger_count' => $request->passenger_count ?? 1,
            'has_luggage' => $request->boolean('has_luggage'),
            'requires_child_seat' => $request->boolean('requires_child_seat'),
            'customer_notes' => $request->customer_notes,

            // Server-derived money.
            'discount_code' => $pricing['discounts'][0]['code'] ?? null,
            'discount_amount' => $pricing['total_discounts'],
            'base_price' => $pricing['base_price'],
            'return_fee' => $pricing['return_fee'],
            'surcharge' => $pricing['total_surcharges'],
            'total_price' => $pricing['subtotal'],
            'taxes' => $pricing['tax_amount'],
            'final_price' => $finalPrice,
            'platform_fee' => $pricing['platform_fee_amount'],
            'driver_earnings' => $pricing['driver_earnings'],

            'payment_type' => $request->payment_type ?? 'none',
            'payment_channel' => $request->payment_channel ?? 'card',
            'advance_amount' => $request->payment_type === 'advance' ? $request->advance_amount : null,
            'status' => 'pending',
            'payment_status' => 'pending',
        ]);

        $this->pricingService->createSnapshot($ride, $pricing);

        // Increment promo code usage only if a code actually discounted this
        // ride, judged on the server's own calculation.
        $appliedCode = $pricing['discounts'][0] ?? null;
        if (($appliedCode['source'] ?? null) === 'promo_code' && $pricing['total_discounts'] > 0) {
            $promoCode = PromoCode::where('code', strtoupper($appliedCode['code']))->first();
            if ($promoCode) {
                $promoCode->incrementUsage();
            }
        }

        // Mark the quote consumed. Already validated in
        // resolveBookingPrice(), and a guest quote is claimed by the client
        // who is booking it.
        if ($quote) {
            $quote->update([
                'converted_to_ride_id' => $ride->id,
                'user_id' => $quote->user_id ?? $request->user()->id,
            ]);
        }

        $this->notificationService->notifyAdmin(
            'ride_booked',
            'Nouvelle réservation de course',
            [
                'Client' => $request->user()->full_name.' ('.$request->user()->email.')',
                'Référence' => $ride->booking_reference,
                'Départ' => $ride->pickup_address,
                'Arrivée' => $ride->dropoff_address,
                'Type de paiement' => match ($ride->payment_type) {
                    'full' => 'Paiement immédiat',
                    'advance' => 'Acompte ('.number_format((float) $ride->advance_amount, 2).' €)',
                    default => 'Sans paiement',
                },
                'Mode de règlement' => match ($ride->payment_channel) {
                    'cash' => 'Espèces (au chauffeur)',
                    'cheque' => 'Chèque (au chauffeur)',
                    default => 'Carte bancaire',
                },
                'Prix total' => number_format($ride->final_price, 2).' €',
            ]
        );

        return $this->sendResponse(
            new RideResource($ride->load(['customer', 'tripType'])),
            'Course réservée avec succès.'
        );
    }

    /**
     * Work out what this booking costs, without trusting the client.
     *
     * With a `quote_id`, the stored quote is the authority: its trip
     * parameters are fed back through PricingService and the result is
     * checked against the price the client was shown, so a booking can
     * neither carry a made-up price nor silently drift from its quote.
     *
     * Without one, the price is recomputed from the request's trip
     * parameters — still server-calculated, never client-supplied.
     *
     * @return array{0: ?RideQuote, 1: array, 2: array} quote, pricing, trip parameters
     *
     * @throws \DomainException when the quote cannot be used
     */
    private function resolveBookingPrice(StoreRideRequest $request): array
    {
        $quote = null;

        if ($request->filled('quote_id')) {
            $quote = RideQuote::where('id', $request->quote_id)->first();

            if (! $quote) {
                throw new \DomainException('Ce devis est introuvable.');
            }

            // A quote belongs to the client who generated it. Guest quotes
            // carry no user_id until they are claimed at booking.
            if ($quote->user_id !== null && $quote->user_id !== $request->user()->id) {
                throw new \DomainException("Ce devis n'est pas le vôtre.");
            }

            if ($quote->converted_to_ride_id !== null) {
                throw new \DomainException('Ce devis a déjà été transformé en réservation.');
            }

            if ($quote->expires_at && $quote->expires_at->isPast()) {
                throw new \DomainException('Ce devis a expiré. Veuillez en générer un nouveau.');
            }
        }

        // Booking straight through without a quote: measure the journey now.
        $directRoute = $quote ? null : $this->billableRoute(
            (float) $request->pickup_latitude,
            (float) $request->pickup_longitude,
            (float) $request->dropoff_latitude,
            (float) $request->dropoff_longitude,
            $request->boolean('is_round_trip'),
        );

        $trip = $quote ? [
            'trip_type_id' => $quote->trip_type_id,
            'pickup_address' => $quote->pickup_address,
            'pickup_latitude' => $quote->pickup_latitude,
            'pickup_longitude' => $quote->pickup_longitude,
            'dropoff_address' => $quote->dropoff_address,
            'dropoff_latitude' => $quote->dropoff_latitude,
            'dropoff_longitude' => $quote->dropoff_longitude,
            'estimated_distance_km' => (float) $quote->estimated_distance_km,
            'estimated_duration_min' => (int) $quote->estimated_duration_min,
            'is_round_trip' => (bool) $quote->is_round_trip,
            'scheduled_at' => $request->scheduled_at ?? $quote->scheduled_at,
            'return_scheduled_at' => $request->return_scheduled_at ?? $quote->return_scheduled_at,
            'discount_code' => $quote->discount_code,
            'customer_type' => $quote->customer_type,
        ] : [
            'trip_type_id' => $request->trip_type_id,
            'pickup_address' => $request->pickup_address,
            'pickup_latitude' => $request->pickup_latitude,
            'pickup_longitude' => $request->pickup_longitude,
            'dropoff_address' => $request->dropoff_address,
            'dropoff_latitude' => $request->dropoff_latitude,
            'dropoff_longitude' => $request->dropoff_longitude,

            // Measured from the coordinates, not read from the request.
            'estimated_distance_km' => $directRoute['distance_km'],
            'estimated_duration_min' => $directRoute['duration_minutes'],
            'is_round_trip' => $request->boolean('is_round_trip'),
            'scheduled_at' => $request->scheduled_at,
            'return_scheduled_at' => $request->return_scheduled_at,
            'discount_code' => $request->discount_code,
            'customer_type' => $request->customer_type,
        ];

        $pricing = $this->pricingService->calculate(
            distanceKm: $trip['estimated_distance_km'],
            isRoundTrip: $trip['is_round_trip'],
            tripTypeId: $trip['trip_type_id'],
            options: [
                'discount_code' => $trip['discount_code'],
                'customer_type' => $trip['customer_type'],
            ],
            user: $request->user(),
        );

        // The client accepted a specific price. If the tariff moved since,
        // refuse rather than charge a different amount than was displayed.
        if ($quote && abs((float) $pricing['final_total'] - (float) $quote->estimated_price) > 0.01) {
            throw new \DomainException(
                'Le tarif a été mis à jour depuis ce devis. Veuillez générer un nouveau devis.'
            );
        }

        return [$quote, $pricing, $trip];
    }

    /**
     * Get a specific ride.
     */
    public function show(string $uuid): JsonResponse
    {
        $ride = Ride::where('uuid', $uuid)
            ->with(['customer', 'driver.user', 'driver.company', 'vehicle.vehicleModel.vehicleBrand', 'tripType', 'waypoints', 'review', 'media'])
            ->firstOrFail();

        $this->authorize('view', $ride);

        return $this->sendResponse(
            new RideResource($ride),
            'Course récupérée avec succès.'
        );
    }

    /**
     * Update a ride.
     */
    public function update(UpdateRideRequest $request, string $uuid): JsonResponse
    {
        $ride = Ride::where('uuid', $uuid)->firstOrFail();

        $this->authorize('update', $ride);

        $ride->update($request->validated());

        return $this->sendResponse(
            new RideResource($ride->fresh(['customer', 'driver', 'tripType'])),
            'Course mise à jour avec succès.'
        );
    }

    /**
     * Cancel a ride (admin only — executes a cancellation requested by the
     * customer/driver, or an admin-initiated one).
     */
    public function cancel(CancelRideRequest $request, string $uuid): JsonResponse
    {
        $ride = Ride::where('uuid', $uuid)->firstOrFail();

        $this->authorize('cancel', $ride);

        $ride->update([
            'status' => 'cancelled_by_admin',
            'cancelled_at' => now(),
            'cancellation_reason' => $request->cancellation_reason,
        ]);

        $ride->driver?->increment('cancelled_rides');

        $this->notificationService->sendRideCancelledNotification($ride->fresh(['customer']));

        return $this->sendResponse(
            new RideResource($ride),
            'Course annulée avec succès.'
        );
    }

    /**
     * Request that a ride be cancelled (customer or assigned driver). The ride
     * is not cancelled yet — an admin reviews the request and calls cancel().
     */
    public function requestCancellation(CancelRideRequest $request, string $uuid): JsonResponse
    {
        $ride = Ride::where('uuid', $uuid)->firstOrFail();

        $this->authorize('requestCancellation', $ride);

        $ride->update([
            'cancellation_requested_at' => now(),
            'cancellation_requested_by' => $request->user()->id,
            'cancellation_reason' => $request->cancellation_reason,
        ]);

        $this->notificationService->notifyAdmin(
            'cancellation_requested',
            'Demande d\'annulation de course',
            [
                'Demandeur' => $request->user()->full_name.' ('.$request->user()->email.')',
                'Référence course' => $ride->booking_reference,
                'Raison' => $request->cancellation_reason,
            ]
        );

        return $this->sendResponse(
            new RideResource($ride),
            "Votre demande d'annulation a été transmise à l'administrateur."
        );
    }

    /**
     * Start a ride (driver action). Requires 4 exterior photos, 1 interior
     * photo and a short video of the vehicle, kept as proof of its condition
     * before the ride begins.
     */
    public function start(StartRideRequest $request, string $uuid): JsonResponse
    {
        $ride = Ride::where('uuid', $uuid)->firstOrFail();

        $this->authorize('start', $ride);

        $this->attachRideConditionMedia($request, $ride, 'ride_start');

        $ride->update([
            'status' => 'in_progress',
            'started_at' => now(),
            'driver_notes' => $request->filled('driver_notes') ? $request->driver_notes : $ride->driver_notes,
        ]);

        return $this->sendResponse(
            new RideResource($ride->fresh(['customer', 'driver.user', 'driver.company', 'tripType', 'media'])),
            'Course démarrée.'
        );
    }

    /**
     * Complete a ride (driver action). Requires the same photo/video
     * documentation as start(), captured again to prove the vehicle's
     * condition at the end of the ride.
     */
    public function complete(CompleteRideRequest $request, string $uuid): JsonResponse
    {
        $ride = Ride::where('uuid', $uuid)->firstOrFail();

        $this->authorize('complete', $ride);

        $this->attachRideConditionMedia($request, $ride, 'ride_complete');

        // One source of truth for the split, shared with PricingService.
        $split = $this->pricingService->commissionFor((float) $ride->final_price);
        $driverEarnings = $split['earnings'];

        $ride->update([
            'status' => 'completed',
            'completed_at' => now(),
            'actual_distance_km' => $request->actual_distance_km,
            'actual_duration_min' => $request->actual_duration_min,
            'driver_notes' => $request->filled('driver_notes') ? $request->driver_notes : $ride->driver_notes,
            'platform_fee' => $split['fee'],
            'driver_earnings' => $driverEarnings,
        ]);

        if ($ride->driver) {
            $ride->driver->increment('total_rides');
            $ride->driver->increment('completed_rides');
            $ride->driver->increment('total_earnings', $driverEarnings);
            $ride->driver->increment('pending_payout', $driverEarnings);
        }

        $this->driverLedgerService->recordRideEarnings($ride->fresh());

        $this->notificationService->sendRideCompletedNotification($ride->fresh(['customer']));

        return $this->sendResponse(
            new RideResource($ride->fresh(['customer', 'driver.user', 'driver.company', 'tripType', 'media'])),
            'Course terminée avec succès.'
        );
    }

    /**
     * Choose how the fare will be settled: card (through Stripe) or cash /
     * cheque handed straight to the driver.
     *
     * Picking cash or cheque warns LCP and, once a driver is assigned, warns
     * him that he has money to collect and declare.
     */
    public function setPaymentChannel(SetPaymentChannelRequest $request, string $uuid): JsonResponse
    {
        $ride = Ride::where('uuid', $uuid)->firstOrFail();

        $this->authorize('setPaymentChannel', $ride);

        if ($ride->driver_collected_at) {
            return $this->sendError('Le paiement a déjà été perçu pour cette course.', [], 422);
        }

        $ride->update(['payment_channel' => $request->payment_channel]);
        $ride = $ride->fresh(['customer', 'driver.user']);

        if (in_array($ride->payment_channel, ['cash', 'cheque'], true)) {
            $label = $ride->payment_channel === 'cheque' ? 'Chèque' : 'Espèces';

            $this->notificationService->notifyAdmin(
                'direct_payment_selected',
                'Paiement direct au chauffeur',
                [
                    'Client' => $ride->customer->full_name.' ('.$ride->customer->email.')',
                    'Référence course' => $ride->booking_reference,
                    'Mode de paiement' => $label,
                    'Montant' => number_format((float) $ride->final_price, 2).' €',
                    'Chauffeur' => $ride->driver?->user->full_name ?? 'Non assigné',
                ]
            );

            $this->notificationService->sendDirectPaymentNotification($ride);
        }

        return $this->sendResponse(
            new RideResource($ride->load(['tripType'])),
            'Mode de paiement mis à jour avec succès.'
        );
    }

    /**
     * Driver declares he received the fare directly from the client.
     *
     * The collected amount goes on his ledger as a negative entry, so once
     * netted against what the ride earned him he is left owing LCP its
     * commission — the amount to recover from him.
     */
    public function collectPayment(CollectPaymentRequest $request, string $uuid): JsonResponse
    {
        $ride = Ride::where('uuid', $uuid)->firstOrFail();

        $this->authorize('collectPayment', $ride);

        if (! in_array($ride->payment_channel, ['cash', 'cheque'], true)) {
            return $this->sendError(
                "Cette course n'est pas réglée en espèces ou par chèque.",
                [],
                422
            );
        }

        if (! $ride->driver_id) {
            return $this->sendError("Aucun chauffeur n'est assigné à cette course.", [], 422);
        }

        if ($ride->driver_collected_at) {
            return $this->sendError('Cet encaissement a déjà été déclaré.', [], 422);
        }

        if (! in_array($ride->status, ['in_progress', 'completed'], true)) {
            return $this->sendError(
                "L'encaissement ne peut être déclaré qu'à partir du début de la course.",
                [],
                422
            );
        }

        $amount = (float) ($request->input('amount') ?? $ride->final_price);

        if ($amount > (float) $ride->final_price) {
            return $this->sendError(
                'Le montant perçu ne peut pas dépasser le prix de la course.',
                [],
                422
            );
        }

        // Recompute LCP's share from the settled fare rather than trusting
        // the stored column: a ride booked without a price yet would carry
        // platform_fee = 0, and both the admin notification below and the
        // "Payé par le client aux chauffeurs" tile read that field.
        $split = $this->pricingService->commissionFor((float) $ride->final_price);

        $ride->update([
            'driver_collected_at' => now(),
            'driver_collected_amount' => $amount,
            'amount_paid' => round((float) $ride->amount_paid + $amount, 2),
            'payment_status' => $amount >= (float) $ride->final_price ? 'paid' : 'authorized',
            'platform_fee' => $split['fee'],
        ]);

        $entry = $this->driverLedgerService->recordDirectCollection(
            $ride->fresh(),
            $ride->payment_channel,
            $amount
        );

        if ($entry && ($request->filled('reference') || $request->filled('notes'))) {
            $entry->update([
                'external_reference' => $request->reference,
                'notes' => $request->notes,
            ]);
        }

        $ride = $ride->fresh(['customer', 'driver.user']);
        $label = $ride->payment_channel === 'cheque' ? 'Chèque' : 'Espèces';

        $this->notificationService->notifyAdmin(
            'direct_payment_collected',
            'Encaissement chauffeur déclaré',
            [
                'Chauffeur' => $ride->driver->user->full_name,
                'Client' => $ride->customer->full_name,
                'Référence course' => $ride->booking_reference,
                'Mode de paiement' => $label,
                'Montant perçu' => number_format($amount, 2).' €',
                'Part LCP à récupérer' => number_format($split['fee'], 2).' €',
            ]
        );

        return $this->sendResponse(
            new RideResource($ride->load(['tripType'])),
            'Encaissement déclaré avec succès.'
        );
    }

    /**
     * Upload and attach the 4 exterior photos, 1 interior photo, and 1 video
     * a driver must provide at both start() and complete(), tagged by stage
     * ('ride_start' or 'ride_complete') so they can be told apart later.
     */
    private function attachRideConditionMedia(StartRideRequest|CompleteRideRequest $request, Ride $ride, string $stage): void
    {
        $positions = ['front', 'back', 'left', 'right'];
        foreach ($request->file('exterior_photos') as $index => $photo) {
            $this->fileStorageService->uploadFile($photo, $ride, $stage, [
                'angle' => 'exterior_'.($positions[$index] ?? $index),
            ]);
        }

        $this->fileStorageService->uploadFile($request->file('interior_photo'), $ride, $stage, [
            'angle' => 'interior',
        ]);

        $this->fileStorageService->uploadFile($request->file('video'), $ride, $stage, [
            'angle' => 'video',
        ]);
    }

    /**
     * Delete a ride (soft delete).
     */
    public function destroy(string $uuid): JsonResponse
    {
        $ride = Ride::where('uuid', $uuid)->firstOrFail();

        $this->authorize('delete', $ride);

        $ride->delete();

        return $this->sendResponse([], 'Course supprimée avec succès.');
    }

    /**
     * Mark a completed ride's driver payout as paid (admin only). The admin
     * pays the driver outside of this application (bank transfer, etc.) and
     * uses this to record that it's been settled.
     */
    public function markDriverPaid(Request $request, string $uuid): JsonResponse
    {
        $ride = Ride::where('uuid', $uuid)->firstOrFail();

        $this->authorize('markDriverPaid', $ride);

        if ($ride->status !== 'completed' || ! $ride->driver_id) {
            return $this->sendError("Cette course n'a pas de paiement chauffeur en attente.", [], 422);
        }

        if ($ride->driver_paid_at) {
            return $this->sendError('Ce paiement a déjà été marqué comme réglé.', [], 422);
        }

        $request->validate([
            'reference' => 'nullable|string|max:255',
        ]);

        $ride->update([
            'driver_paid_at' => now(),
            'driver_paid_by' => $request->user()->id,
        ]);

        if ($ride->driver) {
            $newPending = max(0, (float) $ride->driver->pending_payout - (float) $ride->driver_earnings);
            $ride->driver->update(['pending_payout' => $newPending]);
        }

        $this->driverLedgerService->recordPayoutPaid($ride, $request->user(), $request->input('reference'));

        return $this->sendResponse(
            new RideResource($ride->fresh(['customer', 'driver.user', 'driver.company', 'tripType'])),
            'Paiement chauffeur marqué comme réglé.'
        );
    }

    /**
     * List drivers eligible for manual assignment to this ride (admin only):
     * every approved independent driver plus every driver added by a company
     * (assumed pre-approved), each flagged with whether they're free during
     * the ride's time window or already booked on an overlapping ride.
     */
    public function eligibleDrivers(string $uuid): JsonResponse
    {
        $ride = Ride::where('uuid', $uuid)->firstOrFail();

        $this->authorize('assignDriver', $ride);

        $eligible = $this->driverMatchingService->eligibleDriversForRide($ride);

        $data = $eligible->map(function (array $entry) {
            /** @var \App\Models\DriverProfile $driver */
            $driver = $entry['driver'];
            /** @var ?Ride $conflict */
            $conflict = $entry['conflicting_ride'];

            return [
                'driver_uuid' => $driver->user->uuid,
                'name' => $driver->user->full_name,
                'phone' => $driver->user->phone,
                'rating' => (float) $driver->user->average_rating,
                'company' => $driver->company?->legal_name,
                'is_available' => $entry['is_available'],
                'conflict' => $conflict ? [
                    'booking_reference' => $conflict->booking_reference,
                    'scheduled_at' => $conflict->scheduled_at->toIso8601String(),
                ] : null,
            ];
        })->values();

        return $this->sendResponse($data, 'Chauffeurs éligibles récupérés avec succès.');
    }

    /**
     * Manually assign a driver to a paid, booked ride (admin only).
     */
    public function assignDriver(AssignDriverRequest $request, string $uuid): JsonResponse
    {
        $ride = Ride::where('uuid', $uuid)->firstOrFail();

        $this->authorize('assignDriver', $ride);

        // A cash or cheque fare is only settled at the end of the ride, so
        // it cannot be required to be paid before a driver is assigned.
        //
        // For a card fare, any payment method the client actually went
        // through with counts as "respected" — paid in full, or paid the
        // 1/3 deposit (payment_status 'authorized', not yet 'paid'). Only
        // a ride with no payment step completed at all blocks assignment.
        $isDirectPayment = in_array($ride->payment_channel, ['cash', 'cheque'], true);
        $hasRespectedPaymentMethod = $isDirectPayment
            || in_array($ride->payment_status, ['paid', 'authorized'], true);

        if (! $hasRespectedPaymentMethod) {
            return $this->sendError(
                "Cette course doit être payée (en totalité ou par acompte) avant qu'un chauffeur puisse y être assigné.",
                [],
                422
            );
        }

        $driverUser = User::where('uuid', $request->driver_uuid)->with('driverProfile')->firstOrFail();
        $driver = $driverUser->driverProfile;

        if (! $driver || ! $driver->is_verified) {
            return $this->sendError('Ce chauffeur n\'est pas approuvé.', [], 422);
        }

        $ride->update([
            'driver_id' => $driver->id,
            'vehicle_id' => $driver->vehicle_id,

            // company_id stays whatever the booking set — the société that
            // booked, or null. The driver's employer is its own column.
            'driver_company_id' => $driver->company_id,
            'status' => 'assigned',
            'accepted_at' => now(),
            'admin_notes' => $request->filled('admin_notes')
                ? trim(($ride->admin_notes ? $ride->admin_notes."\n" : '').$request->admin_notes)
                : $ride->admin_notes,
        ]);

        $this->notificationService->sendDriverAssignedNotification($ride->fresh(['customer', 'driver.user', 'driver.company']));

        // The driver only learns there is cash to collect once he is on the
        // ride, so the warning goes out with the assignment.
        if ($isDirectPayment) {
            $this->notificationService->sendDirectPaymentNotification($ride->fresh(['customer', 'driver.user']));
        }

        return $this->sendResponse(
            new RideResource($ride->fresh(['customer', 'driver.user', 'driver.company', 'vehicle.vehicleModel.vehicleBrand', 'tripType'])),
            'Chauffeur assigné avec succès.'
        );
    }
}
