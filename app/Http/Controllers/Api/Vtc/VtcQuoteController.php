<?php

namespace App\Http\Controllers\Api\Vtc;

use App\Http\Controllers\Api\BaseController;
use App\Http\Requests\Vtc\StoreVtcQuoteRequest;
use App\Http\Resources\VtcQuoteResource;
use App\Models\VtcCategory;
use App\Models\VtcQuote;
use App\Services\LocationService;
use App\Services\NotificationService;
use App\Services\VtcPricingService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

class VtcQuoteController extends BaseController
{
    public function __construct(
        private VtcPricingService $pricingService,
        private LocationService $locationService,
        private NotificationService $notificationService,
    ) {}

    /**
     * Simulate a VTC ride: one price per category.
     *
     * No account needed; email and phone are mandatory. Distance and duration
     * are measured from the coordinates — never taken from the request.
     *
     * @tags VTC
     *
     * @unauthenticated
     */
    public function store(StoreVtcQuoteRequest $request): JsonResponse
    {
        $scheduledAt = $request->filled('scheduled_at')
            ? Carbon::parse($request->scheduled_at)
            : now();

        $returnType = $request->input('return_type', 'none');
        $returnAt = $returnType !== 'none' ? Carbon::parse($request->return_scheduled_at) : null;

        if ($returnAt && $returnAt->lessThanOrEqualTo($scheduledAt)) {
            return $this->sendError('Le retour doit être après le départ.', [], 422);
        }

        if ($returnType === 'same_day' && ! $returnAt->isSameDay($scheduledAt)) {
            return $this->sendError('Un aller-retour le même jour doit revenir le jour du départ.', [], 422);
        }

        $stops = $this->stops($request);
        $trip = $this->billableTrip($request, $returnType !== 'none', $stops) + ['scheduled_at' => $scheduledAt];
        $user = auth('api')->user();

        $prices = $this->pricingService->priceAllCategories(
            $trip,
            $user,
            $request->discount_code,
            $request->customer_type,
        );

        if (empty($prices)) {
            return $this->sendError('Aucune catégorie VTC n\'est disponible pour le moment.', [], 422);
        }

        $quote = VtcQuote::create([
            'user_id' => $user?->id,
            'email' => strtolower(trim($request->email)),
            'phone' => trim($request->phone),
            'ride_type' => $this->rideType($scheduledAt),
            'pickup_address' => $request->pickup_address,
            'pickup_latitude' => $request->pickup_latitude,
            'pickup_longitude' => $request->pickup_longitude,
            'dropoff_address' => $request->dropoff_address,
            'dropoff_latitude' => $request->dropoff_latitude,
            'dropoff_longitude' => $request->dropoff_longitude,
            'stops' => $stops ?: null,
            'scheduled_at' => $scheduledAt,
            'requires_date_confirmation' => $request->boolean('requires_date_confirmation'),
            'return_type' => $returnType,
            'return_scheduled_at' => $returnAt,
            'passenger_count' => (int) $request->passenger_count,
            'luggage_cabin' => (int) $request->input('luggage_cabin', 0),
            'luggage_hold' => (int) $request->input('luggage_hold', 0),
            'booking_for_other' => $request->boolean('booking_for_other'),
            'passenger_name' => $request->boolean('booking_for_other') ? $request->passenger_name : null,
            'passenger_phone' => $request->boolean('booking_for_other') ? $request->passenger_phone : null,
            'estimated_distance_km' => $trip['distance_km'],
            'estimated_duration_min' => $trip['duration_minutes'],
            'discount_code' => $request->discount_code ? strtoupper($request->discount_code) : null,
            'customer_type' => $request->customer_type,
            'prices' => $prices,
            'accepts_marketing' => $request->boolean('accepts_marketing'),
            'ip_address' => $request->ip(),
            'expires_at' => now()->addHours((int) config('lcp.vtc.quote_ttl_hours', 24)),
        ]);

        $cheapest = collect($prices)->where('available', true)->min('final_total');
        if ($this->shouldAlertAdmin($request, $quote->email)) {
            $this->alertAdmin($quote, $user, $cheapest);
        }

        return $this->sendResponse(new VtcQuoteResource($quote), 'Simulation VTC générée avec succès.');
    }

    /**
     * The lead is always kept; the admin e-mail is not sent for every
     * simulation, or a bot could flood the inbox: once an hour per e-mail
     * address, and at most a few an hour per IP.
     */
    private function shouldAlertAdmin(Request $request, string $email): bool
    {
        if (! Cache::add('vtc:sim-alert:'.sha1($email), 1, now()->addHour())) {
            return false;
        }

        return RateLimiter::attempt('vtc:sim-alert-ip:'.$request->ip(), 5, fn () => true, 3600);
    }

    private function alertAdmin(VtcQuote $quote, ?\App\Models\User $user, mixed $cheapest): void
    {
        $this->notificationService->notifyAdmin(
            'vtc_simulation',
            'Nouvelle simulation VTC',
            [
                'Client' => $user ? $user->full_name.' ('.$user->email.')' : $quote->email,
                'Téléphone' => $quote->phone,
                'Type' => $quote->ride_type === 'immediate' ? 'Immédiate' : 'Plus tard',
                'Départ' => $quote->pickup_address,
                'Arrivée' => $quote->dropoff_address,
                'Date' => $quote->scheduled_at->format('d/m/Y à H:i'),
                'À partir de' => $cheapest !== null ? number_format($cheapest, 2, ',', ' ').' €' : '—',
            ]
        );
    }

    /**
     * Show a VTC simulation. The UUID is the access key, as for a guest it is
     * the only thing tying them to their simulation.
     *
     * @tags VTC
     *
     * @unauthenticated
     */
    public function show(string $uuid): JsonResponse
    {
        $quote = VtcQuote::with(['selectedCategory', 'selectedBrand', 'user'])->where('uuid', $uuid)->firstOrFail();

        $user = auth('api')->user();
        if ($quote->user_id && (! $user || ($user->id !== $quote->user_id && ! $user->isAdmin()))) {
            return $this->sendError('Accès non autorisé.', [], 403);
        }

        return $this->sendResponse(new VtcQuoteResource($quote), 'Simulation VTC récupérée avec succès.');
    }

    /**
     * Choose a category (and optionally a brand) on a simulation. The price is
     * recomputed server-side, brand supplement included.
     *
     * @tags VTC
     *
     * @unauthenticated
     */
    public function select(Request $request, string $uuid): JsonResponse
    {
        $request->validate([
            'category_id' => ['required', 'string', 'exists:vtc_categories,uuid'],
            'vehicle_brand_id' => ['nullable', 'integer', 'exists:vehicle_brands,id'],
        ]);

        $quote = VtcQuote::where('uuid', $uuid)->firstOrFail();

        $user = auth('api')->user();
        if ($quote->user_id && (! $user || ($user->id !== $quote->user_id && ! $user->isAdmin()))) {
            return $this->sendError('Accès non autorisé.', [], 403);
        }

        // Modification is only possible until the booking exists (decision Q14).
        if ($quote->converted_to_vtc_ride_id) {
            return $this->sendError('Cette simulation a déjà été réservée et ne peut plus être modifiée.', [], 422);
        }

        if ($quote->isExpired()) {
            return $this->sendError('Cette simulation a expiré, veuillez en générer une nouvelle.', [], 422);
        }

        $category = VtcCategory::active()->with('pricingRule')->where('uuid', $request->category_id)->first();
        if (! $category) {
            return $this->sendError('Cette catégorie n\'est plus disponible.', [], 422);
        }

        if (! $category->fits($quote->passenger_count, $quote->totalLuggage())) {
            return $this->sendError('Cette catégorie ne peut pas accueillir le nombre de passagers ou de bagages demandé.', [], 422);
        }

        $brandId = $request->vehicle_brand_id ? (int) $request->vehicle_brand_id : null;
        if ($brandId && ! $this->pricingService->brandOptions($category)->contains('vehicle_brand_id', $brandId)) {
            return $this->sendError('Cette marque n\'est pas proposée pour cette catégorie.', [], 422);
        }

        $pricing = $this->pricingService->price(
            $category,
            $quote->pricingTrip(),
            $brandId,
            $quote->user,
            $quote->discount_code,
            $quote->customer_type,
        );

        $quote->update([
            'selected_vtc_category_id' => $category->id,
            'selected_vehicle_brand_id' => $pricing['vehicle_brand_id'],
            'selected_pricing' => $pricing,
            'selected_price' => $pricing['final_total'],
            'selected_at' => now(),
        ]);

        return $this->sendResponse(
            new VtcQuoteResource($quote->fresh(['selectedCategory', 'selectedBrand', 'user'])),
            'Catégorie sélectionnée avec succès.'
        );
    }

    /**
     * The logged-in client's VTC simulations.
     *
     * @tags VTC
     *
     * @authenticated
     */
    public function mine(Request $request): AnonymousResourceCollection
    {
        $quotes = VtcQuote::with(['selectedCategory', 'selectedBrand'])
            ->where('user_id', $request->user()->id)
            ->latest()
            ->paginate($request->input('per_page', 15));

        return VtcQuoteResource::collection($quotes);
    }

    /**
     * Étapes as stored: [{address, latitude, longitude}, …] in order.
     *
     * @return array<int, array{address: string, latitude: float, longitude: float}>
     */
    private function stops(StoreVtcQuoteRequest $request): array
    {
        return collect($request->input('stops', []))
            ->map(fn ($s) => [
                'address' => trim((string) $s['address']),
                'latitude' => (float) $s['latitude'],
                'longitude' => (float) $s['longitude'],
            ])
            ->values()
            ->all();
    }

    /**
     * Server-measured billable route through every étape; a round trip bills
     * both legs (the return goes back the same way).
     *
     * @return array{distance_km: float, duration_minutes: int, legs: int, is_round_trip: bool, passengers: int, luggage: int, pickup: array, dropoff: array, stops: array}
     */
    private function billableTrip(StoreVtcQuoteRequest $request, bool $isRoundTrip, array $stops = []): array
    {
        $pickup = ['latitude' => (float) $request->pickup_latitude, 'longitude' => (float) $request->pickup_longitude, 'address' => $request->pickup_address];
        $dropoff = ['latitude' => (float) $request->dropoff_latitude, 'longitude' => (float) $request->dropoff_longitude, 'address' => $request->dropoff_address];

        $points = [$pickup, ...$stops, $dropoff];
        $distance = 0.0;
        $duration = 0;
        for ($i = 0; $i < count($points) - 1; $i++) {
            $leg = $this->locationService->routeDistance(
                $points[$i]['latitude'], $points[$i]['longitude'],
                $points[$i + 1]['latitude'], $points[$i + 1]['longitude'],
            );
            $distance += (float) $leg['distance_km'];
            $duration += (int) $leg['duration_minutes'];
        }

        $legs = $isRoundTrip ? 2 : 1;

        return [
            'distance_km' => round($distance * $legs, 2),
            'duration_minutes' => $duration * $legs,
            'legs' => $legs,
            'is_round_trip' => $isRoundTrip,
            'pickup' => $pickup,
            'dropoff' => $dropoff,
            'stops' => $stops,
            'passengers' => (int) $request->passenger_count,
            'luggage' => (int) $request->input('luggage_cabin', 0) + (int) $request->input('luggage_hold', 0),
        ];
    }

    private function rideType(Carbon $scheduledAt): string
    {
        $limit = now()->addHours((int) config('lcp.vtc.immediate_max_hours', 3));

        return $scheduledAt->lessThanOrEqualTo($limit) ? 'immediate' : 'scheduled';
    }
}
