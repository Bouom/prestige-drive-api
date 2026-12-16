<?php

namespace App\Services;

use App\Models\User;
use App\Models\VtcProviderProfile;
use App\Models\VtcRide;
use App\Models\VtcVehicleProfile;
use App\Support\FrenchDepartments;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Scheduled ("plus tard") VTC rides offered to drivers (vtc_spec.md §5.7):
 *
 *  - only rides of a category the driver is allowed and his chosen vehicle
 *    is placed in, of the requested brand if any, fitting the vehicle;
 *  - picked up within reach of his activity zone (lcp.vtc.marketplace_reach_km);
 *  - visible but locked while more than lcp.vtc.unlock_days_before days ahead;
 *  - first driver to confirm wins (row lock); the 2 h spacing rule applies;
 *  - admins assign and withdraw freely, bypassing the spacing rule and the lock.
 */
class VtcMarketplaceService
{
    public function __construct(
        private VtcSchedulingService $scheduling,
        private VtcProviderService $providers,
        private NotificationService $notifications,
    ) {}

    /**
     * The driver's enrolment, checked fit to work.
     *
     * @throws DomainException
     */
    public function driverProvider(User $user): VtcProviderProfile
    {
        $provider = $this->providers->providerFor($user);

        if (! $provider || ! $provider->hasDriverDocuments() || ! $provider->driverProfile) {
            throw new DomainException('Réservé aux chauffeurs inscrits au service VTC.');
        }
        if ($provider->status === 'blocked') {
            throw new DomainException('Votre compte VTC est bloqué'.($provider->block_reason ? ' : '.$provider->block_reason : '.'));
        }
        if ($provider->status !== 'active') {
            throw new DomainException('Votre compte VTC doit être validé avant de pouvoir prendre des courses.');
        }
        if ($provider->driverProfile->isBlocked()) {
            throw new DomainException('Votre compte chauffeur est bloqué (document expiré ou décision de l\'administration).');
        }
        if ($provider->provider_type === 'company_driver' && ! $provider->companyProvider()?->isActive()) {
            throw new DomainException('Votre société n\'est pas active pour le service VTC.');
        }

        return $provider;
    }

    /**
     * Validated vehicles a driver may work with: his own, or his société's.
     *
     * @return Collection<int, VtcVehicleProfile>
     */
    public function vehiclesFor(VtcProviderProfile $provider): Collection
    {
        $owner = $provider->provider_type === 'company_driver' ? $provider->companyProvider() : $provider;

        return $owner
            ? $owner->vehicles()->where('status', 'validated')->with(['vehicle.vehicleModel.vehicleBrand', 'categories'])->get()
            : collect();
    }

    /**
     * Rides offered to the driver, each with whether he can take it now.
     *
     * @return Collection<int, array{ride: VtcRide, locked: bool, unlocks_at: ?\Carbon\Carbon, can_claim: bool, reasons: string[]}>
     */
    public function offersFor(VtcProviderProfile $provider): Collection
    {
        $vehicle = $provider->selectedVehicle;
        $categoryIds = $provider->categories()->pluck('vtc_categories.id');
        $madRequested = \App\Models\VtcMadDriverRequest::where('vtc_provider_profile_id', $provider->id)->pluck('vtc_ride_id');

        return VtcRide::with(['category', 'vehicleBrand'])
            ->where('status', 'awaiting_driver')
            // Immediate rides reach the marketplace only when dispatch found nobody.
            ->where(fn ($q) => $q->whereIn('ride_type', ['scheduled', 'mad'])->orWhereNotNull('published_to_marketplace_at'))
            ->whereNull('driver_id')
            ->where('is_blocked', false)
            // A published immediate ride was due "now" when booked: still open.
            ->where(fn ($q) => $q->where('scheduled_at', '>', now())->orWhereNotNull('published_to_marketplace_at'))
            ->whereIn('vtc_category_id', $categoryIds)
            ->orderBy('scheduled_at')
            ->get()
            ->filter(fn (VtcRide $ride) => $this->withinReach($provider, $ride))
            // Only rides the vehicle of the day can carry are offered (spec §5.7);
            // mise à disposition rides stay visible, locked.
            ->filter(fn (VtcRide $ride) => ! $vehicle || $ride->ride_type === 'mad' || $this->vehicleReasons($vehicle, $ride) === [])
            ->map(function (VtcRide $ride) use ($provider, $vehicle, $madRequested) {
                // Mise à disposition: visible but locked — requested by reference, assigned by admin.
                if ($ride->ride_type === 'mad') {
                    return [
                        'ride' => $ride,
                        'locked' => true,
                        'unlocks_at' => null,
                        'can_claim' => false,
                        'is_mad' => true,
                        'requested' => $madRequested->contains($ride->id),
                        'reasons' => ["Mise à disposition : demandez-la avec la référence {$ride->booking_reference}, l'attribution est faite par notre équipe."],
                    ];
                }

                $reasons = $vehicle
                    ? $this->blockers($provider, $vehicle, $ride)
                    : ['Choisissez le véhicule avec lequel vous travaillez.'];

                $unlocksAt = $this->unlocksAt($ride);
                $locked = $unlocksAt->isFuture();
                if ($locked) {
                    $reasons[] = 'Course disponible à partir du '.$unlocksAt->format('d/m/Y').'.';
                }

                return [
                    'ride' => $ride,
                    'locked' => $locked,
                    'unlocks_at' => $locked ? $unlocksAt : null,
                    'can_claim' => $reasons === [],
                    'is_mad' => false,
                    'requested' => false,
                    'reasons' => $reasons,
                ];
            })
            ->values();
    }

    /**
     * "Je confirme vouloir prendre cette course" — first confirmed wins.
     *
     * @throws DomainException
     */
    public function claim(User $user, string $uuid): VtcRide
    {
        $provider = $this->driverProvider($user);
        $vehicle = $provider->selectedVehicle;
        if (! $vehicle) {
            throw new DomainException('Choisissez le véhicule avec lequel vous travaillez avant de prendre une course.');
        }

        $ride = DB::transaction(function () use ($provider, $vehicle, $uuid, $user) {
            $ride = VtcRide::where('uuid', $uuid)->lockForUpdate()->firstOrFail();

            $offered = $ride->ride_type === 'scheduled' || $ride->published_to_marketplace_at !== null;
            if ($ride->status !== 'awaiting_driver' || $ride->driver_id || $ride->is_blocked || ! $offered) {
                throw new DomainException('Cette course a déjà été prise ou n\'est plus disponible.');
            }
            if ($this->unlocksAt($ride)->isFuture()) {
                throw new DomainException('Cette course n\'est pas encore ouverte aux chauffeurs.');
            }
            if (! $this->withinReach($provider, $ride)) {
                throw new DomainException('Cette course est hors de votre zone d\'activité.');
            }
            if (! $provider->categories()->whereKey($ride->vtc_category_id)->exists()) {
                throw new DomainException('Vous n\'êtes pas autorisé sur cette catégorie.');
            }
            if ($reasons = $this->blockers($provider, $vehicle, $ride)) {
                throw new DomainException(implode(' ', $reasons));
            }

            $this->attach($ride, $provider, $vehicle, $user, 'Course prise par le chauffeur');

            return $ride;
        });

        $this->afterAssignment($ride, 'Course VTC prise par un chauffeur');

        return $ride;
    }

    /**
     * Admin assignment: spacing rule and 11-day lock do not apply, the
     * driver's account and vehicle must still be valid.
     *
     * @throws DomainException
     */
    public function assign(VtcRide $ride, VtcProviderProfile $provider, ?VtcVehicleProfile $vehicle, User $admin): VtcRide
    {
        if ($ride->isFinished() || $ride->hasStarted()) {
            throw new DomainException('Cette course ne peut plus être attribuée.');
        }
        if (! $provider->isActive() || ! $provider->driverProfile || $provider->driverProfile->isBlocked()) {
            throw new DomainException('Ce chauffeur n\'est pas actif pour le service VTC.');
        }

        $vehicle ??= $provider->selectedVehicle;
        if (! $vehicle || ! $this->vehiclesFor($provider)->contains('id', $vehicle->id)) {
            throw new DomainException('Choisissez un véhicule validé de ce chauffeur.');
        }

        DB::transaction(function () use ($ride, $provider, $vehicle, $admin) {
            $ride = VtcRide::whereKey($ride->id)->lockForUpdate()->firstOrFail();
            if (! in_array($ride->status, ['awaiting_driver', 'on_hold'], true) || $ride->driver_id) {
                throw new DomainException('Cette course ne peut plus être attribuée.');
            }
            $this->attach($ride, $provider, $vehicle, $admin, 'Course attribuée par l\'administration à '.$provider->displayName());
        });

        $ride = $ride->fresh();
        $this->afterAssignment($ride, 'Course VTC attribuée par l\'administration');

        return $ride;
    }

    /**
     * Driver withdrawal (désistement) or admin withdrawal (retrait): the ride
     * goes back to the marketplace.
     *
     * @throws DomainException
     */
    public function withdraw(VtcRide $ride, User $by, string $reason): void
    {
        if (! in_array($ride->status, VtcRide::DRIVER_ASSIGNED_STATUSES, true)) {
            throw new DomainException('Cette course ne peut plus être retirée à son chauffeur.');
        }

        $previousDriver = $ride->driver?->user;

        $ride->transitionTo('awaiting_driver', ($by->isAdmin() ? 'Retirée par l\'administration : ' : 'Désistement du chauffeur : ').$reason, $by, [
            'driver_id' => null,
            'vehicle_id' => null,
            'driver_company_id' => null,
            'accepted_at' => null,
            'assigned_by' => null,
            // Contacts must go again to the next driver.
            'details_sent_at' => null,
            'reminder_sent_at' => null,
        ]);

        $this->notifications->notifyAdmin('vtc_driver_withdrawn', 'Course VTC remise en ligne', [
            'Référence' => $ride->booking_reference,
            'Date' => $ride->scheduled_at->format('d/m/Y à H:i'),
            'Chauffeur' => $previousDriver?->full_name ?? '—',
            'Par' => $by->isAdmin() ? 'Administration' : 'Chauffeur',
            'Motif' => $reason,
        ]);

        if ($by->isAdmin() && $previousDriver) {
            $this->notifications->sendVtcProviderNotice($previousDriver, 'Course retirée', "La course {$ride->booking_reference} du {$ride->scheduled_at->format('d/m/Y à H:i')} vous a été retirée : {$reason}");
        }
    }

    /**
     * Why this driver + vehicle cannot take the ride (empty = he can).
     *
     * @return string[]
     */
    public function blockers(VtcProviderProfile $provider, VtcVehicleProfile $vehicle, VtcRide $ride): array
    {
        $reasons = $this->vehicleReasons($vehicle, $ride);

        if ($conflict = $this->scheduling->conflict($provider->driverProfile, $ride)) {
            $reasons[] = $conflict['message'];
        }

        return $reasons;
    }

    /**
     * Why the vehicle itself cannot carry the ride: validation, category,
     * requested brand, seats and luggage.
     *
     * @return string[]
     */
    private function vehicleReasons(VtcVehicleProfile $vehicle, VtcRide $ride): array
    {
        $reasons = [];
        $car = $vehicle->vehicle;

        if ($vehicle->status !== 'validated') {
            $reasons[] = 'Votre véhicule n\'est pas validé.';
        }
        if (! $vehicle->categories->contains('id', $ride->vtc_category_id)) {
            $reasons[] = 'Votre véhicule n\'est pas dans la catégorie '.$ride->category?->name.'.';
        }
        if ($ride->vehicle_brand_id && $car?->vehicleModel?->vehicle_brand_id !== $ride->vehicle_brand_id) {
            $reasons[] = 'Le client a demandé un véhicule '.$ride->vehicleBrand?->name.'.';
        }
        if ($car && $ride->passenger_count > $car->passenger_capacity) {
            $reasons[] = 'Votre véhicule a trop peu de places.';
        }
        if ($car && $car->luggage_capacity !== null && ($ride->luggage_cabin + $ride->luggage_hold) > $car->luggage_capacity) {
            $reasons[] = 'Votre véhicule ne peut pas prendre tous les bagages.';
        }

        return $reasons;
    }

    public function unlocksAt(VtcRide $ride): \Carbon\Carbon
    {
        return $ride->scheduled_at->copy()->subDays((int) config('lcp.vtc.unlock_days_before', 10))->startOfDay();
    }

    public function withinReach(VtcProviderProfile $provider, VtcRide $ride): bool
    {
        // A société's driver works in his société's zone.
        $zone = $provider->provider_type === 'company_driver'
            ? ($provider->companyProvider()?->activity_departments ?? [])
            : ($provider->activity_departments ?? []);

        $distance = FrenchDepartments::distanceToZone((float) $ride->pickup_latitude, (float) $ride->pickup_longitude, $zone);

        return $distance !== null && $distance <= (int) config('lcp.vtc.marketplace_reach_km', 130);
    }

    /**
     * Put the driver and vehicle on the ride (caller holds the row lock).
     */
    public function attach(VtcRide $ride, VtcProviderProfile $provider, VtcVehicleProfile $vehicle, User $by, string $reason): void
    {
        $ride->transitionTo('assigned', $reason.' '.$provider->displayName(), $by, [
            'driver_id' => $provider->driver_profile_id,
            'vehicle_id' => $vehicle->vehicle_id,
            'driver_company_id' => $provider->provider_type === 'company_driver' ? $provider->company_id : null,
            'accepted_at' => now(),
            'assigned_by' => $by->isAdmin() ? $by->id : null,
            'dispatch_status' => null,
        ]);
    }

    /**
     * Inside the details window, contacts go out at once rather than at the
     * next scheduler run.
     */
    public function afterAssignment(VtcRide $ride, string $adminTitle): void
    {
        $ride = $ride->fresh(['customer', 'driver.user', 'vehicle.vehicleModel.vehicleBrand', 'category', 'vehicleBrand']);

        if ($ride->scheduled_at->lte(now()->addHours((int) config('lcp.vtc.details_hours_before', 24)))) {
            $ride->update(['details_sent_at' => now()]);
            $this->notifications->sendVtcContactDetails($ride);
        } else {
            $this->notifications->sendVtcDriverAssigned($ride);
        }

        $this->notifications->notifyAdmin('vtc_ride_assigned', $adminTitle, [
            'Référence' => $ride->booking_reference,
            'Chauffeur' => $ride->driver?->user?->full_name,
            'Véhicule' => trim(($ride->vehicle?->vehicleModel?->vehicleBrand?->name ?? '').' '.($ride->vehicle?->vehicleModel?->name ?? '').' '.($ride->vehicle?->license_plate ?? '')),
            'Date' => $ride->scheduled_at->format('d/m/Y à H:i'),
        ]);
    }
}
