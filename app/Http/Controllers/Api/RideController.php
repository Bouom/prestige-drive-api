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
use Illuminate\Support\Facades\DB;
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
            'vehicle.vehicleModel.vehicleBrand', 'tripType', 'waypoints',
        ]);

        // Scope by the space the caller is browsing, not by who they are: a
        // chauffeur in "Espace Client" wants the rides he booked, not the
        // ones he drove.
        match ($this->resolveSpace($request, $user)) {
            // Admin sees every ride (including hidden ones, unless filtered).
            'admin' => $request->has('is_hidden_from_users')
                ? $query->where('is_hidden_from_users', $request->boolean('is_hidden_from_users'))
                : null,

            // Chauffeur: sees pool of available rides, or rides assigned to him. Never sees hidden rides.
            'driver' => $query->where('is_hidden_from_users', false)->where(function ($q) use ($user, $request) {
                $driverProfile = $user->driverProfile;
                $driverId = $driverProfile?->id;

                if ($request->input('scope') === 'available' || $request->boolean('available')) {
                    $q->whereIn('status', ['confirmed', 'pending'])->whereNull('driver_id');
                } elseif ($request->input('scope') === 'mine' || $request->boolean('mine')) {
                    $q->where('driver_id', $driverId);
                } else {
                    $q->where('driver_id', $driverId)
                        ->orWhere(function ($pool) {
                            $pool->whereIn('status', ['confirmed', 'pending'])->whereNull('driver_id');
                        });
                }
            }),

            // A société's own space covers both sides: what it booked, and what its drivers were assigned.
            'company' => $query->where('is_hidden_from_users', false)->where(function ($q) use ($user) {
                $companyIds = $user->companies()->pluck('companies.id');
                $q->whereIn('company_id', $companyIds)
                    ->orWhereIn('driver_company_id', $companyIds);
            }),

            // Customer sees only non-hidden rides they booked.
            default => $query->where('customer_id', $user->id)->where('is_hidden_from_users', false),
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
     * Get details of a single quote (public/guest or authenticated client).
     */
    public function showQuote(int $id): JsonResponse
    {
        $quote = RideQuote::with([
            'user',
            'tripType',
            'vehicleBrand',
            'vehicleModel',
            'convertedToRide',
        ])->findOrFail($id);

        return $this->sendResponse(
            new RideQuoteResource($quote),
            'Détails de la simulation récupérés avec succès.'
        );
    }

    /**
     * Get the authenticated user's ride quotes (simulations).
     */
    public function myQuotes(Request $request): AnonymousResourceCollection
    {
        $userId = $request->user()->id;

        // Auto-link any unconsumed quotes whose ride was already booked by this user
        $unlinkedQuotes = RideQuote::where('user_id', $userId)
            ->whereNull('converted_to_ride_id')
            ->get();

        foreach ($unlinkedQuotes as $quote) {
            $matchingRide = Ride::where('customer_id', $userId)
                ->where('pickup_address', $quote->pickup_address)
                ->where('dropoff_address', $quote->dropoff_address)
                ->latest()
                ->first();

            if ($matchingRide) {
                $quote->update(['converted_to_ride_id' => $matchingRide->id]);
            }
        }

        $quotes = RideQuote::where('user_id', $userId)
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

        // `rides.scheduled_at` is NOT NULL. The form request lets it through
        // empty (a quote may carry it), so when neither the request nor the
        // quote supplied a date, say so instead of failing on the insert.
        if (empty($trip['scheduled_at'])) {
            return $this->sendError('Veuillez indiquer la date et l\'heure de la course.', ['scheduled_at' => ['La date et l\'heure de la course sont obligatoires.']], 422);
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

        // A client or société books as itself; when an admin books on behalf of a
        // client from a quote, the ride belongs to the client specified on the quote.
        $customerUser = ($quote && $quote->user_id && $request->user()->isAdmin())
            ? $quote->user
            : $request->user();

        $companyId = $customerUser->isCompany()
            ? $customerUser->companies()->value('companies.id')
            : null;

        $ride = Ride::create([
            'customer_id' => $customerUser->id,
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
            if ($quote->user_id !== null && $quote->user_id !== $request->user()->id && ! $request->user()->isAdmin()) {
                throw new \DomainException("Ce devis n'est pas le vôtre.");
            }

            if ($quote->converted_to_ride_id !== null) {
                throw new \DomainException('Ce devis a déjà été transformé en réservation.');
            }

            if ($quote->expires_at && $quote->expires_at->isPast()) {
                throw new \DomainException('Ce devis a expiré. Veuillez en générer un nouveau.');
            }
        } else {
            // Fallback: look for a recent unconsumed quote for this user matching the route
            $quote = RideQuote::where(function ($q) use ($request) {
                $q->where('user_id', $request->user()->id)
                    ->orWhere('guest_email', $request->user()->email);
            })
                ->whereNull('converted_to_ride_id')
                ->where('pickup_address', $request->pickup_address)
                ->where('dropoff_address', $request->dropoff_address)
                ->latest()
                ->first();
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

        $pricingOptions = [
            'discount_code' => $trip['discount_code'],
            'customer_type' => $trip['customer_type'],
        ];

        if ($quote) {
            if ($quote->rate_per_km !== null) {
                $pricingOptions['custom_rate_per_km'] = (float) $quote->rate_per_km;
            }
            if ($quote->return_fee !== null) {
                $pricingOptions['custom_return_fee'] = (float) $quote->return_fee;
            }
            if ($quote->discount_amount !== null && $quote->discount_authorized_by !== null) {
                $customDiscount = collect($quote->pricing_breakdown['discounts'] ?? [])
                    ->firstWhere('source', 'custom_discount');
                $pricingOptions['custom_discount_amount'] = $customDiscount['amount'] ?? (float) $quote->discount_amount;
                $pricingOptions['discount_authorized_by'] = $quote->discount_authorized_by;
            }
        }

        $pricing = $this->pricingService->calculate(
            distanceKm: $trip['estimated_distance_km'],
            isRoundTrip: $trip['is_round_trip'],
            tripTypeId: $trip['trip_type_id'],
            options: $pricingOptions,
            user: $quote?->user ?? $request->user(),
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

        $data = $request->validated();

        if ($request->user()->isAdmin() && isset($data['final_price'])) {
            $finalPrice = (float) $data['final_price'];
            $basePrice = isset($data['base_price']) ? (float) $data['base_price'] : round($finalPrice / 1.20, 2);
            $taxes = round($finalPrice - $basePrice, 2);

            ['fee' => $platformFee, 'earnings' => $driverEarnings] = $this->pricingService->commissionFor($finalPrice);

            $data['final_price'] = $finalPrice;
            $data['base_price'] = $basePrice;
            $data['total_price'] = $basePrice;
            $data['taxes'] = $taxes;
            $data['platform_fee'] = $platformFee;
            $data['driver_earnings'] = $driverEarnings;
        }

        if (isset($data['payment_type'])) {
            if ($data['payment_type'] === 'advance') {
                $baseForAdvance = isset($data['final_price']) ? (float) $data['final_price'] : (float) $ride->final_price;
                $data['advance_amount'] = round($baseForAdvance / 3, 2);
            } elseif ($data['payment_type'] === 'full') {
                $data['advance_amount'] = null;
            }
        }

        // Handle waypoints if provided
        if ($request->has('waypoints')) {
            $ride->waypoints()->delete();
            $waypoints = $request->input('waypoints') ?? [];
            foreach ($waypoints as $index => $wp) {
                if (! empty($wp['address'])) {
                    $ride->waypoints()->create([
                        'sequence' => $wp['sequence'] ?? ($index + 1),
                        'address' => $wp['address'],
                        'latitude' => $wp['latitude'] ?? 0,
                        'longitude' => $wp['longitude'] ?? 0,
                        'waypoint_type' => 'stop',
                    ]);
                }
            }
            unset($data['waypoints']);
        }

        $ride->update($data);

        return $this->sendResponse(
            new RideResource($ride->fresh(['customer', 'driver.user', 'driver.company', 'vehicle.vehicleModel.vehicleBrand', 'tripType', 'waypoints'])),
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

        $ride->recordStatusChange('cancelled_by_admin', $request->cancellation_reason, $request->user());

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

        // If ride is pending with no driver assigned and no payment made, cancel immediately
        if ($ride->status === 'pending' && is_null($ride->driver_id) && ((float) $ride->amount_paid) == 0.0) {
            $ride->update([
                'status' => 'cancelled_by_customer',
                'cancelled_at' => now(),
                'cancellation_reason' => $request->cancellation_reason,
            ]);

            $this->notificationService->notifyAdmin(
                'ride_cancelled',
                'Réservation annulée par le client',
                [
                    'Client' => $request->user()->full_name.' ('.$request->user()->email.')',
                    'Référence course' => $ride->booking_reference,
                    'Motif' => $request->cancellation_reason,
                ]
            );

            return $this->sendResponse(
                new RideResource($ride),
                'Votre réservation a été annulée avec succès.'
            );
        }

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

        $ride->recordStatusChange('in_progress', 'Course démarrée', $request->user());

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

        $ride->recordStatusChange('completed', 'Course terminée', $request->user());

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
     * Delete/hide a ride online (admin only).
     * The ride remains in the database and visible to admin, but is hidden from both client and driver.
     */
    public function destroy(string $uuid): JsonResponse
    {
        $ride = Ride::where('uuid', $uuid)->firstOrFail();

        $this->authorize('delete', $ride);

        $ride->update(['is_hidden_from_users' => true]);
        $ride->recordStatusChange($ride->status, 'Course supprimée en ligne (masquée pour le client et le chauffeur)', auth()->user());

        return $this->sendResponse(
            new RideResource($ride->fresh(['customer', 'driver.user', 'vehicle.vehicleModel.vehicleBrand', 'tripType'])),
            'Course masquée en ligne avec succès. Elle reste conservée et consultable côté administration.'
        );
    }

    /**
     * Hide a ride from public/client/driver views (admin only).
     */
    public function hide(Request $request, string $uuid): JsonResponse
    {
        return $this->destroy($uuid);
    }

    /**
     * Unhide/restore a ride online (admin only).
     */
    public function unhide(Request $request, string $uuid): JsonResponse
    {
        $ride = Ride::where('uuid', $uuid)->firstOrFail();

        $this->authorize('hide', $ride);

        $ride->update(['is_hidden_from_users' => false]);
        $ride->recordStatusChange($ride->status, 'Course réaffichée en ligne par l\'administrateur', $request->user());

        return $this->sendResponse(
            new RideResource($ride->fresh(['customer', 'driver.user', 'vehicle.vehicleModel.vehicleBrand', 'tripType'])),
            'Course réaffichée en ligne avec succès.'
        );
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
            /** @var Ride|\App\Models\VtcRide|null $conflict */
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

        if ($driver->isBlocked()) {
            return $this->sendError('Ce chauffeur est bloqué (document expiré ou décision de l\'administration).', [], 422);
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

        $ride->recordStatusChange('assigned', 'Course attribuée par l\'administrateur au chauffeur '.$driverUser->full_name, $request->user());

        return $this->sendResponse(
            new RideResource($ride->fresh(['customer', 'driver.user', 'driver.company', 'vehicle.vehicleModel.vehicleBrand', 'tripType'])),
            'Chauffeur attribué avec succès.'
        );
    }

    /**
     * Unassign the driver from an assigned ride (admin only).
     * The ride passes to 'pending' (on hold) so drivers can see it but cannot take it until admin activates it.
     */
    public function unassignDriver(Request $request, string $uuid): JsonResponse
    {
        $ride = Ride::where('uuid', $uuid)->firstOrFail();

        $this->authorize('unassignDriver', $ride);

        if (! $ride->driver_id) {
            return $this->sendError('Aucun chauffeur n\'est attribué à cette course.', [], 422);
        }

        if (in_array($ride->status, ['in_progress', 'completed'])) {
            return $this->sendError('Impossible de retirer le chauffeur d\'une course déjà démarrée ou terminée.', [], 422);
        }

        $oldDriverName = $ride->driver?->user?->full_name ?? 'Inconnu';

        $ride->update([
            'driver_id' => null,
            'vehicle_id' => null,
            'driver_company_id' => null,
            'accepted_at' => null,
            'status' => 'pending',
        ]);

        $ride->recordStatusChange('pending', "Chauffeur ({$oldDriverName}) retiré par l'administrateur. Course remise en attente.", $request->user());

        return $this->sendResponse(
            new RideResource($ride->fresh(['customer', 'driver.user', 'driver.company', 'vehicle.vehicleModel.vehicleBrand', 'tripType'])),
            'Chauffeur retiré avec succès. La course a été remise en attente.'
        );
    }

    /**
     * Driver claims an available confirmed ride from the pool (first come, first served).
     */
    public function claim(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        if (! $user->isDriver() || ! $user->driverProfile) {
            return $this->sendError('Seuls les chauffeurs peuvent prendre une course.', [], 403);
        }

        $driver = $user->driverProfile;
        if (! $driver->is_verified) {
            return $this->sendError('Votre profil chauffeur doit être validé par l\'administration pour prendre des courses.', [], 403);
        }

        if ($driver->isBlocked()) {
            return $this->sendError('Votre compte est bloqué (document expiré ou décision de l\'administration). Mettez vos documents à jour pour reprendre des courses.', [], 403);
        }

        // Already booked on the VTC service at that time.
        $claimedRide = Ride::where('uuid', $uuid)->first();
        if ($claimedRide && ($vtc = app(DriverMatchingService::class)->findOverlappingVtcRide($driver, $claimedRide))) {
            return $this->sendError("Vous avez déjà la course VTC {$vtc->booking_reference} sur ce créneau.", [], 409);
        }

        return DB::transaction(function () use ($uuid, $user, $driver) {
            $ride = Ride::where('uuid', $uuid)->lockForUpdate()->firstOrFail();

            $this->authorize('claim', $ride);

            if ($ride->is_hidden_from_users) {
                return $this->sendError('Cette course n\'est plus disponible.', [], 404);
            }

            if ($ride->status !== 'confirmed' || ! is_null($ride->driver_id)) {
                return $this->sendError('Cette course a déjà été prise ou n\'est plus disponible.', [], 409);
            }

            $ride->update([
                'driver_id' => $driver->id,
                'vehicle_id' => $driver->vehicle_id,
                'driver_company_id' => $driver->company_id,
                'status' => 'assigned',
                'accepted_at' => now(),
            ]);

            $ride->recordStatusChange('assigned', 'Course prise par le chauffeur '.$user->full_name, $user);

            // Notify customer that a driver took the ride
            $this->notificationService->sendDriverAssignedNotification($ride->fresh(['customer', 'driver.user', 'driver.company']));

            if (in_array($ride->payment_channel, ['cash', 'cheque'], true)) {
                $this->notificationService->sendDirectPaymentNotification($ride->fresh(['customer', 'driver.user']));
            }

            // Notify admin
            $this->notificationService->notifyAdmin(
                'ride_claimed',
                'Course prise par un chauffeur',
                [
                    'Chauffeur' => $user->full_name.' ('.$user->email.')',
                    'Course' => $ride->booking_reference,
                    'Départ' => $ride->pickup_address,
                    'Arrivée' => $ride->dropoff_address,
                    'Date' => $ride->scheduled_at?->format('d/m/Y à H:i'),
                ]
            );

            return $this->sendResponse(
                new RideResource($ride->fresh(['customer', 'driver.user', 'driver.company', 'vehicle.vehicleModel.vehicleBrand', 'tripType'])),
                'Félicitations, vous avez pris en charge cette course avec succès !'
            );
        });
    }

    /**
     * Driver declines/drops a previously taken ride before departure date with a mandatory reason.
     */
    public function decline(Request $request, string $uuid): JsonResponse
    {
        $request->validate([
            'reason' => 'required|string|min:5|max:1000',
        ], [
            'reason.required' => 'Le motif du désistement est obligatoire.',
            'reason.min' => 'Le motif doit contenir au moins 5 caractères.',
        ]);

        $user = $request->user();
        if (! $user->isDriver() || ! $user->driverProfile) {
            return $this->sendError('Action non autorisée.', [], 403);
        }

        return DB::transaction(function () use ($request, $uuid, $user) {
            $ride = Ride::where('uuid', $uuid)->lockForUpdate()->firstOrFail();

            $this->authorize('decline', $ride);

            if ($ride->scheduled_at && $ride->scheduled_at <= now()) {
                return $this->sendError('La date de départ de la course est déjà arrivée ou dépassée. Vous ne pouvez plus vous désister directement.', [], 422);
            }

            if ($ride->status !== 'assigned') {
                return $this->sendError('Impossible de vous désister d\'une course déjà démarrée ou terminée.', [], 422);
            }

            $driverName = $user->full_name;
            $reason = $request->input('reason');

            $ride->update([
                'driver_id' => null,
                'vehicle_id' => null,
                'driver_company_id' => null,
                'accepted_at' => null,
                'status' => 'confirmed',
                'driver_notes' => trim(($ride->driver_notes ? $ride->driver_notes."\n" : '')."Désistement ({$driverName}) le ".now()->format('d/m/Y H:i').' : '.$reason),
            ]);

            $ride->recordStatusChange('confirmed', "Désistement du chauffeur {$driverName} - Motif : {$reason}", $user);

            // Re-broadcast to all OTHER active drivers that the ride is available again
            $this->notificationService->notifyActiveDriversRideAvailable(
                $ride->fresh(),
                "La course {$ride->booking_reference} est de nouveau disponible suite au désistement d'un chauffeur.",
                $user->id
            );

            // Notify admin
            $this->notificationService->notifyAdmin(
                'ride_declined',
                'Désistement chauffeur sur une course',
                [
                    'Chauffeur' => $driverName.' ('.$user->email.')',
                    'Course' => $ride->booking_reference,
                    'Motif' => $reason,
                    'Statut' => 'Remise en disponibilité (Confirmée)',
                ]
            );

            return $this->sendResponse(
                new RideResource($ride->fresh(['customer', 'tripType'])),
                'Vous avez décliné la course. Elle a été remise à disposition des autres chauffeurs.'
            );
        });
    }

    /**
     * Put a ride on hold (status pending) so drivers can see it but cannot claim it (admin only).
     */
    public function hold(Request $request, string $uuid): JsonResponse
    {
        $ride = Ride::where('uuid', $uuid)->firstOrFail();

        $this->authorize('hold', $ride);

        if (in_array($ride->status, ['in_progress', 'completed', 'cancelled_by_customer', 'cancelled_by_driver', 'cancelled_by_admin'])) {
            return $this->sendError('Impossible de mettre en attente une course en cours, terminée ou annulée.', [], 422);
        }

        $ride->update([
            'status' => 'pending',
        ]);

        $ride->recordStatusChange('pending', 'Course mise en attente par l\'administrateur', $request->user());

        return $this->sendResponse(
            new RideResource($ride->fresh(['customer', 'driver.user', 'vehicle.vehicleModel.vehicleBrand', 'tripType'])),
            'Course mise en attente. Les chauffeurs peuvent la voir mais ne peuvent pas la prendre.'
        );
    }

    /**
     * Activate a ride so drivers can claim it (admin only).
     */
    public function activate(Request $request, string $uuid): JsonResponse
    {
        $ride = Ride::where('uuid', $uuid)->firstOrFail();

        $this->authorize('activate', $ride);

        $ride->update([
            'status' => 'confirmed',
            'date_confirmed_at' => now(),
            'requires_date_confirmation' => false,
        ]);

        $ride->recordStatusChange('confirmed', 'Course activée par l\'administrateur', $request->user());

        // Notify active drivers
        $this->notificationService->notifyActiveDriversRideAvailable($ride->fresh());

        return $this->sendResponse(
            new RideResource($ride->fresh(['customer', 'driver.user', 'vehicle.vehicleModel.vehicleBrand', 'tripType'])),
            'Course activée avec succès. Une notification a été envoyée aux chauffeurs actifs.'
        );
    }

    /**
     * Validate/confirm a ride (admin only).
     */
    public function validateRide(Request $request, string $uuid): JsonResponse
    {
        return $this->activate($request, $uuid);
    }
}
