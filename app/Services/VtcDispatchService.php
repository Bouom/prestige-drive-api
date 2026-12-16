<?php

namespace App\Services;

use App\Models\User;
use App\Models\VtcDispatchOffer;
use App\Models\VtcProviderProfile;
use App\Models\VtcRide;
use App\Support\FrenchDepartments;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Immediate rides, Uber-like (vtc_spec.md §5.7bis, decision Q12):
 *
 *   1. the nearest suitable online driver gets an offer for
 *      lcp.vtc.dispatch.offer_seconds (30 s);
 *   2. declined or expired → next driver, widening the radius
 *      (lcp.vtc.dispatch.radii_km) up to max_attempts offers;
 *   3. nobody → the ride is published on the marketplace and the admin alerted.
 *
 * Web only: drivers keep their tab open and poll; every poll (driver offers,
 * client ride status) and a 15-second scheduled tick advance expired offers,
 * so no step waits on a single process.
 */
class VtcDispatchService
{
    public function __construct(
        private VtcMarketplaceService $marketplace,
        private NotificationService $notifications,
    ) {}

    /**
     * Start (or restart, after a désistement) the search for a driver.
     */
    public function start(VtcRide $ride): void
    {
        if ($ride->ride_type !== 'immediate' || $ride->status !== 'awaiting_driver' || $ride->driver_id) {
            return;
        }

        $ride->update([
            'dispatch_status' => 'searching',
            'dispatch_started_at' => $ride->dispatch_started_at ?? now(),
            'published_to_marketplace_at' => null,
        ]);

        $this->offerNext($ride->fresh());
    }

    /**
     * Expire every overdue offer and move each ride on. Cheap when nothing
     * is overdue; called on every poll.
     */
    public function tick(): int
    {
        $count = 0;

        VtcDispatchOffer::pending()
            ->where('expires_at', '<=', now())
            ->with('ride')
            ->get()
            ->each(function (VtcDispatchOffer $offer) use (&$count) {
                $moved = DB::transaction(function () use ($offer) {
                    $offer = VtcDispatchOffer::whereKey($offer->id)->lockForUpdate()->first();
                    if ($offer->response !== null) {
                        return false;
                    }
                    $offer->update(['response' => 'expired', 'responded_at' => now()]);

                    return true;
                });

                if ($moved) {
                    $this->offerNext($offer->ride->fresh());
                    $count++;
                }
            });

        return $count;
    }

    /**
     * Pending offers for this driver (normally zero or one).
     *
     * @return Collection<int, VtcDispatchOffer>
     */
    public function pendingFor(VtcProviderProfile $provider): Collection
    {
        $this->tick();

        return VtcDispatchOffer::pending()
            ->where('vtc_provider_profile_id', $provider->id)
            ->where('expires_at', '>', now())
            ->with(['ride.category', 'ride.vehicleBrand'])
            ->get();
    }

    /**
     * @throws DomainException
     */
    public function accept(User $user, string $offerUuid): VtcRide
    {
        $provider = $this->marketplace->driverProvider($user);

        $ride = DB::transaction(function () use ($provider, $offerUuid, $user) {
            $offer = VtcDispatchOffer::where('uuid', $offerUuid)
                ->where('vtc_provider_profile_id', $provider->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($offer->response !== null || $offer->expires_at->isPast()) {
                throw new DomainException('Cette proposition a expiré.');
            }

            $ride = VtcRide::whereKey($offer->vtc_ride_id)->lockForUpdate()->firstOrFail();
            if ($ride->status !== 'awaiting_driver' || $ride->driver_id) {
                // Retire the offer; the refusal is thrown after the commit, or it would roll this back.
                $offer->update(['response' => 'cancelled', 'responded_at' => now()]);

                return null;
            }

            $vehicle = $offer->vehicle ?? $provider->selectedVehicle;
            if (! $vehicle || $vehicle->status !== 'validated') {
                throw new DomainException('Votre véhicule n\'est plus validé.');
            }

            $offer->update(['response' => 'accepted', 'responded_at' => now()]);
            $this->marketplace->attach($ride, $provider, $vehicle, $user, 'Course immédiate acceptée par');

            return $ride;
        });

        if (! $ride) {
            throw new DomainException('Cette course n\'est plus disponible.');
        }

        $this->marketplace->afterAssignment($ride, 'Course VTC immédiate acceptée');

        return $ride->fresh();
    }

    /**
     * @throws DomainException
     */
    public function decline(User $user, string $offerUuid): void
    {
        $provider = $this->marketplace->driverProvider($user);

        $offer = DB::transaction(function () use ($provider, $offerUuid) {
            $offer = VtcDispatchOffer::where('uuid', $offerUuid)
                ->where('vtc_provider_profile_id', $provider->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($offer->response !== null) {
                throw new DomainException('Cette proposition n\'est plus active.');
            }
            $offer->update(['response' => 'declined', 'responded_at' => now()]);

            return $offer;
        });

        $this->offerNext($offer->ride->fresh());
    }

    /**
     * Stop looking (client cancelled, admin took over…).
     */
    public function stop(VtcRide $ride): void
    {
        VtcDispatchOffer::pending()->where('vtc_ride_id', $ride->id)->update(['response' => 'cancelled', 'responded_at' => now()]);

        if ($ride->dispatch_status !== null) {
            $ride->update(['dispatch_status' => null]);
        }
    }

    /**
     * Online drivers' approximate positions for the client map: snapped to
     * a ~500 m grid, no identity (privacy).
     *
     * @return array<int, array{latitude: float, longitude: float, categories: string[]}>
     */
    public function nearbyDrivers(float $latitude, float $longitude, float $radiusKm = 30): array
    {
        return $this->freshOnlineProviders()
            ->map(function (VtcProviderProfile $p) use ($latitude, $longitude, $radiusKm) {
                $distance = FrenchDepartments::haversine($latitude, $longitude, (float) $p->current_latitude, (float) $p->current_longitude);
                if ($distance > $radiusKm) {
                    return null;
                }

                return [
                    'latitude' => round((float) $p->current_latitude / 0.005) * 0.005,
                    'longitude' => round((float) $p->current_longitude / 0.005) * 0.005,
                    'categories' => $p->selectedVehicle?->categories->pluck('name')->all() ?? [],
                ];
            })
            ->filter()
            ->unique(fn ($d) => $d['latitude'].','.$d['longitude'])
            ->take(50)
            ->values()
            ->all();
    }

    private function offerNext(VtcRide $ride): void
    {
        if ($ride->status !== 'awaiting_driver' || $ride->driver_id || $ride->dispatch_status === 'published') {
            return;
        }

        // One live offer at a time per ride.
        if (VtcDispatchOffer::pending()->where('vtc_ride_id', $ride->id)->where('expires_at', '>', now())->exists()) {
            return;
        }

        $maxAttempts = (int) config('lcp.vtc.dispatch.max_attempts', 5);
        if ($ride->dispatch_attempts >= $maxAttempts) {
            $this->publish($ride);

            return;
        }

        $candidate = $this->nearestCandidate($ride);
        if (! $candidate) {
            $this->publish($ride);

            return;
        }

        [$provider, $distance] = $candidate;

        VtcDispatchOffer::create([
            'vtc_ride_id' => $ride->id,
            'vtc_provider_profile_id' => $provider->id,
            'vtc_vehicle_profile_id' => $provider->selected_vtc_vehicle_profile_id,
            'attempt' => $ride->dispatch_attempts + 1,
            'distance_km' => round($distance, 2),
            'expires_at' => now()->addSeconds((int) config('lcp.vtc.dispatch.offer_seconds', 30)),
        ]);

        $ride->update(['dispatch_status' => 'offered', 'dispatch_attempts' => $ride->dispatch_attempts + 1]);

        if ($user = $provider->driverProfile?->user) {
            $this->notifications->sendVtcInApp($user, 'Nouvelle course immédiate', "Course à {$distance} km — répondez dans les 30 secondes.", $ride);
        }
    }

    /**
     * Nearest online, fitting, not-yet-asked driver, searching ring by ring.
     *
     * @return array{0: VtcProviderProfile, 1: float}|null
     */
    private function nearestCandidate(VtcRide $ride): ?array
    {
        $alreadyAsked = VtcDispatchOffer::where('vtc_ride_id', $ride->id)->pluck('vtc_provider_profile_id');
        $busy = VtcDispatchOffer::pending()->where('expires_at', '>', now())->pluck('vtc_provider_profile_id');

        $candidates = $this->freshOnlineProviders()
            ->reject(fn ($p) => $alreadyAsked->contains($p->id) || $busy->contains($p->id))
            ->filter(fn ($p) => $p->categories->contains('id', $ride->vtc_category_id))
            ->filter(fn ($p) => $p->selectedVehicle && $this->marketplace->blockers($p, $p->selectedVehicle, $ride) === [])
            ->map(fn ($p) => [$p, FrenchDepartments::haversine(
                (float) $ride->pickup_latitude, (float) $ride->pickup_longitude,
                (float) $p->current_latitude, (float) $p->current_longitude,
            )])
            ->sortBy(fn ($pair) => $pair[1])
            ->values();

        $radii = array_values(array_filter((array) config('lcp.vtc.dispatch.radii_km', [5, 10, 20])));
        $ring = $radii[min($ride->dispatch_attempts, count($radii) - 1)] ?? 20;
        $widest = max($radii ?: [20]);

        // Nearest within the current ring, else widen at once rather than wait.
        return $candidates->first(fn ($pair) => $pair[1] <= $ring)
            ?? $candidates->first(fn ($pair) => $pair[1] <= $widest);
    }

    /**
     * Active drivers online with a recent position and a selected vehicle.
     *
     * @return Collection<int, VtcProviderProfile>
     */
    private function freshOnlineProviders(): Collection
    {
        $ttl = (int) config('lcp.vtc.dispatch.location_ttl_seconds', 120);

        return VtcProviderProfile::with([
            'driverProfile.user', 'driverProfile.company', 'categories',
            'selectedVehicle.vehicle.vehicleModel', 'selectedVehicle.categories',
        ])
            ->where('status', 'active')
            ->where('is_online', true)
            ->whereIn('provider_type', ['independent', 'company_driver'])
            ->whereNotNull('selected_vtc_vehicle_profile_id')
            ->whereNotNull('current_latitude')
            ->where('location_updated_at', '>=', now()->subSeconds($ttl))
            ->get()
            ->reject(fn ($p) => ! $p->driverProfile || $p->driverProfile->isBlocked())
            ->values();
    }

    private function publish(VtcRide $ride): void
    {
        $ride->update(['dispatch_status' => 'published', 'published_to_marketplace_at' => now()]);

        $this->notifications->notifyAdmin('vtc_dispatch_failed', 'Course immédiate sans chauffeur', [
            'Référence' => $ride->booking_reference,
            'Départ' => $ride->pickup_address,
            'Propositions envoyées' => (string) $ride->dispatch_attempts,
            'Action' => 'Attribuer manuellement — la course est aussi visible par tous les chauffeurs',
        ]);

        if ($ride->customer) {
            $this->notifications->sendVtcInApp($ride->customer, 'Recherche de chauffeur en cours', "Nous recherchons toujours un chauffeur pour votre course {$ride->booking_reference}. Notre équipe s'en occupe.", $ride);
        }
    }
}
