<?php

namespace App\Http\Controllers\Api\Admin\Vtc;

use App\Http\Controllers\Api\BaseController;
use App\Http\Resources\VtcRideResource;
use App\Models\VtcProviderProfile;
use App\Models\VtcRide;
use App\Models\VtcVehicleProfile;
use App\Services\AuditLogger;
use App\Services\VtcBookingService;
use App\Services\VtcMarketplaceService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Admin control over VTC bookings: hold, release, block, cancel, notes.
 * Assignment / withdrawal bypass the drivers' spacing rule and 11-day lock.
 */
class VtcRideAdminController extends BaseController
{
    private const RELATIONS = ['customer', 'category', 'vehicleBrand', 'driver.user', 'vehicle.vehicleModel.vehicleBrand'];

    public function __construct(
        private VtcBookingService $bookingService,
        private VtcMarketplaceService $marketplace,
    ) {}

    /**
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $rides = VtcRide::with(self::RELATIONS)
            ->when($request->filled('status'), fn ($q) => $q->whereIn('status', explode(',', $request->status)))
            ->when($request->filled('ride_type'), fn ($q) => $q->where('ride_type', $request->ride_type))
            ->when($request->boolean('cancellation_requested'), fn ($q) => $q->whereNotNull('cancellation_requested_at')
                ->whereNotIn('status', VtcRide::CANCELLED_STATUSES))
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = '%'.$request->search.'%';
                $q->where(fn ($w) => $w->where('booking_reference', 'like', $term)
                    ->orWhere('pickup_address', 'like', $term)
                    ->orWhere('dropoff_address', 'like', $term)
                    ->orWhereHas('customer', fn ($c) => $c->where('email', 'like', $term)
                        ->orWhere('last_name', 'like', $term)
                        ->orWhere('phone', 'like', $term)));
            })
            ->orderBy(
                in_array($request->sort, ['scheduled_at', 'created_at', 'final_price'], true) ? $request->sort : 'scheduled_at',
                $request->input('direction', 'desc') === 'asc' ? 'asc' : 'desc'
            )
            ->paginate($request->input('per_page', 20));

        return VtcRideResource::collection($rides);
    }

    /**
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function show(string $uuid): JsonResponse
    {
        $ride = VtcRide::with([...self::RELATIONS, 'statusHistory.changedBy', 'dispatchOffers.provider.driverProfile.user'])->where('uuid', $uuid)->firstOrFail();

        return $this->sendResponse(new VtcRideResource($ride), 'Course VTC récupérée avec succès.');
    }

    /**
     * Put a ride on hold (mise en attente): out of the driver pool.
     *
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function hold(Request $request, string $uuid): JsonResponse
    {
        $ride = VtcRide::where('uuid', $uuid)->firstOrFail();

        if (! in_array($ride->status, ['awaiting_driver', 'assigned'], true)) {
            return $this->sendError('Seule une course en attente de chauffeur ou attribuée peut être mise en attente.', [], 422);
        }

        $ride->transitionTo('on_hold', $request->input('reason', 'Mise en attente par l\'administration'));

        return $this->respond($ride, 'Course mise en attente.');
    }

    /**
     * Release a held ride back to awaiting a driver.
     *
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function release(string $uuid): JsonResponse
    {
        $ride = VtcRide::where('uuid', $uuid)->firstOrFail();

        if ($ride->status !== 'on_hold') {
            return $this->sendError('Cette course n\'est pas en attente.', [], 422);
        }

        $ride->transitionTo($ride->driver_id ? 'assigned' : 'awaiting_driver', 'Remise en ligne par l\'administration');

        return $this->respond($ride, 'Course remise en ligne.');
    }

    /**
     * Block / unblock: the ride stays listed but no driver can take it.
     *
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function setBlocked(Request $request, string $uuid): JsonResponse
    {
        $request->validate(['blocked' => 'required|boolean']);
        $ride = VtcRide::where('uuid', $uuid)->firstOrFail();

        $ride->update(['is_blocked' => $request->boolean('blocked')]);
        AuditLogger::log(
            $ride->is_blocked ? 'vtc.ride.blocked' : 'vtc.ride.unblocked',
            ($ride->is_blocked ? 'Blocage' : 'Déblocage')." de la course VTC {$ride->booking_reference}",
            $ride,
            tags: ['vtc', 'ride']
        );

        return $this->respond($ride, $ride->is_blocked ? 'Course bloquée.' : 'Course débloquée.');
    }

    /**
     * Execute a cancellation (client request or admin decision).
     *
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function cancel(Request $request, string $uuid): JsonResponse
    {
        $request->validate([
            'reason' => 'required|string|min:3|max:1000',
            'cancelled_by' => 'sometimes|in:client,admin',
        ]);

        $ride = VtcRide::where('uuid', $uuid)->firstOrFail();

        if ($ride->isFinished()) {
            return $this->sendError('Cette course est déjà terminée ou annulée.', [], 422);
        }

        // A client's request executed by admin is still a client cancellation.
        $status = $request->input('cancelled_by', $ride->cancellation_requested_at ? 'client' : 'admin') === 'client'
            ? 'cancelled_by_client'
            : 'cancelled_by_admin';

        // A client's late request still carries its fee (vtc_spec.md §6.4).
        $fee = $status === 'cancelled_by_client'
            ? app(\App\Services\VtcCancellationPolicy::class)->forClient($ride)['fee']
            : 0.0;

        $this->bookingService->cancel($ride, $status, $request->reason, $request->user(), $fee);

        AuditLogger::log('vtc.ride.cancelled', "Annulation de la course VTC {$ride->booking_reference}", $ride, tags: ['vtc', 'ride']);

        return $this->respond($ride, 'Course annulée.');
    }

    /**
     * Active VTC drivers for a ride, with what would normally stop each of
     * them (shown to the admin, who may still assign).
     *
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function eligibleDrivers(string $uuid): JsonResponse
    {
        $ride = VtcRide::with(['category', 'vehicleBrand'])->where('uuid', $uuid)->firstOrFail();

        $drivers = VtcProviderProfile::with(['driverProfile.user', 'categories', 'selectedVehicle.vehicle.vehicleModel.vehicleBrand', 'selectedVehicle.categories'])
            ->whereIn('provider_type', ['independent', 'company_driver'])
            ->where('status', 'active')
            ->get()
            ->map(function (VtcProviderProfile $provider) use ($ride) {
                $vehicles = $this->marketplace->vehiclesFor($provider);
                $vehicle = $provider->selectedVehicle ?? $vehicles->first();
                $notes = $vehicle ? $this->marketplace->blockers($provider, $vehicle, $ride) : ['Aucun véhicule validé.'];

                if (! $provider->categories->contains('id', $ride->vtc_category_id)) {
                    $notes[] = 'Catégorie non autorisée pour ce chauffeur.';
                }
                if (! $this->marketplace->withinReach($provider, $ride)) {
                    $notes[] = 'Hors zone d\'activité.';
                }

                return [
                    'provider_id' => $provider->uuid,
                    'name' => $provider->displayName(),
                    'phone' => $provider->driverProfile?->user?->phone,
                    'is_online' => $provider->is_online,
                    'vehicles' => $vehicles->map(fn ($v) => [
                        'id' => $v->uuid,
                        'label' => trim(($v->vehicle?->vehicleModel?->vehicleBrand?->name ?? '').' '.($v->vehicle?->vehicleModel?->name ?? '').' — '.$v->vehicle?->license_plate),
                        'selected' => $provider->selected_vtc_vehicle_profile_id === $v->id,
                    ])->values(),
                    'notes' => $notes,
                    'fits' => $notes === [],
                ];
            })
            ->sortByDesc('fits')
            ->values();

        return $this->sendResponse($drivers, 'Chauffeurs VTC.');
    }

    /**
     * Attribuer — admin may bypass the spacing rule and the 11-day lock.
     *
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function assign(Request $request, string $uuid): JsonResponse
    {
        $request->validate([
            'provider_id' => 'required|string|exists:vtc_provider_profiles,uuid',
            'vehicle_id' => 'nullable|string|exists:vtc_vehicle_profiles,uuid',
        ]);

        $ride = VtcRide::where('uuid', $uuid)->firstOrFail();
        $provider = VtcProviderProfile::where('uuid', $request->provider_id)->firstOrFail();
        $vehicle = $request->vehicle_id ? VtcVehicleProfile::where('uuid', $request->vehicle_id)->first() : null;

        if ($ride->driver_id) {
            return $this->sendError('Retirez d\'abord le chauffeur actuel.', [], 422);
        }

        try {
            $this->marketplace->assign($ride, $provider, $vehicle, $request->user());
        } catch (DomainException $e) {
            return $this->sendError($e->getMessage(), [], 422);
        }

        // Only once the assignment holds: a refused one must not cancel the search.
        app(\App\Services\VtcDispatchService::class)->stop($ride->fresh());

        AuditLogger::log('vtc.ride.assigned', "Attribution de la course VTC {$ride->booking_reference} à ".$provider->displayName(), $ride, tags: ['vtc', 'ride']);

        return $this->respond($ride, 'Chauffeur attribué.');
    }

    /**
     * Retirer la course au chauffeur — back to the marketplace.
     *
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function withdraw(Request $request, string $uuid): JsonResponse
    {
        $request->validate(['reason' => 'required|string|min:3|max:1000']);
        $ride = VtcRide::with('driver.user')->where('uuid', $uuid)->firstOrFail();

        try {
            $this->marketplace->withdraw($ride, $request->user(), $request->reason);
        } catch (DomainException $e) {
            return $this->sendError($e->getMessage(), [], 422);
        }

        // An immediate ride is searched for again at once.
        app(\App\Services\VtcDispatchService::class)->start($ride->fresh());

        AuditLogger::log('vtc.ride.withdrawn', "Retrait du chauffeur de la course VTC {$ride->booking_reference}", $ride, tags: ['vtc', 'ride']);

        return $this->respond($ride, 'Course retirée au chauffeur et remise en ligne.');
    }

    /**
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function updateNotes(Request $request, string $uuid): JsonResponse
    {
        $request->validate(['admin_notes' => 'nullable|string|max:5000']);
        $ride = VtcRide::where('uuid', $uuid)->firstOrFail();
        $ride->update(['admin_notes' => $request->admin_notes]);

        return $this->respond($ride, 'Notes enregistrées.');
    }

    private function respond(VtcRide $ride, string $message): JsonResponse
    {
        return $this->sendResponse(
            new VtcRideResource($ride->fresh([...self::RELATIONS, 'statusHistory.changedBy'])),
            $message
        );
    }
}
