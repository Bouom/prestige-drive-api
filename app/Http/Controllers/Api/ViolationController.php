<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\Violation\ReviewViolationRequest;
use App\Http\Requests\Violation\StoreViolationRequest;
use App\Http\Resources\ViolationResource;
use App\Models\Ride;
use App\Models\Violation;
use App\Services\FileStorageService;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

/**
 * PV (traffic fines).
 *
 * A client who receives a PV for one of his rides uploads it here. It goes
 * to the ADMIN only — never straight to the driver. The admin checks the
 * ticket's date and time against the ride to confirm our driver actually
 * had the vehicle at that moment, decides who carries the fine, and only
 * then forwards it to the driver.
 */
class ViolationController extends BaseController
{
    public function __construct(
        private FileStorageService $fileStorageService,
        private NotificationService $notificationService,
    ) {}

    /**
     * List PVs visible to the caller.
     *
     * Clients see the ones they reported, drivers only the ones an admin
     * has forwarded to them, admins see everything.
     *
     * @tags Violations
     *
     * @authenticated
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();

        $query = Violation::with(['ride', 'driver.user', 'reportedBy', 'media']);

        // Scoped by the space being browsed. A chauffeur who is also a client
        // sees the PVs he reported under "Espace Client", and only the ones
        // an admin forwarded to him under "Espace Chauffeur".
        match ($this->resolveSpace($request, $user)) {
            'admin' => $query->when(
                $request->filled('review_status'),
                fn ($q) => $q->where('review_status', $request->review_status)
            ),
            'driver' => $query->visibleToDriver()->where('driver_id', $user->driverProfile->id),
            default => $query->where('reported_by', $user->id),
        };

        $violations = $query->orderByDesc('violation_date')
            ->paginate($request->input('per_page', 15));

        return ViolationResource::collection($violations);
    }

    /**
     * Show one PV.
     *
     * @tags Violations
     *
     * @authenticated
     */
    public function show(string $uuid): JsonResponse
    {
        $violation = Violation::where('uuid', $uuid)
            ->with(['ride', 'driver.user', 'reportedBy', 'verifiedBy', 'media'])
            ->firstOrFail();

        $this->authorize('view', $violation);

        return $this->sendResponse(new ViolationResource($violation), 'PV récupéré avec succès.');
    }

    /**
     * Upload a PV received for one of your rides.
     *
     * Notifies the admin only — the driver hears nothing until the admin
     * has checked the ticket against the ride.
     *
     * @tags Violations
     *
     * @authenticated
     */
    public function store(StoreViolationRequest $request): JsonResponse
    {
        $ride = Ride::where('uuid', $request->ride_uuid)->firstOrFail();

        $this->authorize('create', Violation::class);

        // A client may only report a PV for a ride he took.
        if (! $request->user()->isAdmin() && $request->user()->id !== $ride->customer_id) {
            return $this->sendError("Cette course n'est pas la vôtre.", [], 403);
        }

        $violation = DB::transaction(function () use ($request, $ride) {
            $violation = Violation::create([
                'ride_id' => $ride->id,
                'driver_id' => $ride->driver_id,
                'vehicle_id' => $ride->vehicle_id,
                'reported_by' => $request->user()->id,
                'violation_type' => $request->violation_type,
                'violation_date' => $request->violation_date,
                'location' => $request->location,
                'fine_amount' => $request->fine_amount,
                'ticket_number' => $request->ticket_number,
                'responsible_party' => 'pending',
                'review_status' => 'submitted',
            ]);

            $media = $this->fileStorageService->uploadFile(
                $request->file('document'),
                $violation,
                'violations',
                ['category' => 'violation_ticket']
            );

            $violation->update(['ticket_document_url' => $media->file_path]);

            return $violation;
        });

        $violation->load(['ride', 'driver.user']);

        $this->notificationService->notifyAdmin(
            'violation_reported',
            'Nouveau PV transmis par un client',
            [
                'Client' => $request->user()->full_name.' ('.$request->user()->email.')',
                'Référence course' => $ride->booking_reference,
                'Date du PV' => $violation->violation_date->format('d/m/Y H:i'),
                'Course effectuée' => $ride->started_at
                    ? $ride->started_at->format('d/m/Y H:i').' → '.($ride->completed_at?->format('H:i') ?? 'en cours')
                    : 'Course non démarrée',
                'Chauffeur' => $violation->driver?->user->full_name ?? 'Non assigné',
                'Montant' => number_format((float) $violation->fine_amount, 2).' €',
            ]
        );

        return $this->sendResponse(
            new ViolationResource($violation),
            'PV transmis à l\'administration avec succès.'
        );
    }

    /**
     * Admin: record the verification decision and forward the PV to the
     * driver.
     *
     * @tags Admin - Violations
     *
     * @authenticated
     */
    public function verify(ReviewViolationRequest $request, string $uuid): JsonResponse
    {
        $violation = Violation::where('uuid', $uuid)->with(['ride', 'driver.user'])->firstOrFail();

        $this->authorize('review', $violation);

        if ($violation->review_status === 'forwarded') {
            return $this->sendError('Ce PV a déjà été transmis au chauffeur.', [], 422);
        }

        if (! $violation->driver_id) {
            return $this->sendError(
                "Aucun chauffeur n'est rattaché à ce PV, il ne peut pas être transmis.",
                [],
                422
            );
        }

        $violation->update([
            'responsible_party' => $request->responsible_party,
            'admin_notes' => $request->admin_notes,
            'review_status' => 'forwarded',
            'verified_at' => now(),
            'verified_by' => $request->user()->id,
            'forwarded_at' => now(),
        ]);

        \App\Services\AuditLogger::log(
            'violation.verified_forwarded',
            "Validation et transmission du PV #{$violation->id} ({$violation->fine_amount} €) au chauffeur ".($violation->driver?->user->full_name ?? 'Inconnu')." — Responsabilité : {$request->responsible_party}",
            $violation,
            tags: ['pv', 'contravention', 'chauffeur']
        );

        $this->notificationService->sendViolationForwardedNotification($violation->fresh(['ride', 'driver.user']));

        return $this->sendResponse(
            new ViolationResource($violation->fresh(['ride', 'driver.user', 'reportedBy'])),
            'PV vérifié et transmis au chauffeur.'
        );
    }

    /**
     * Admin: reject a PV that does not concern LCP — the timestamp falls
     * outside the ride, or our driver did not have the vehicle.
     *
     * @tags Admin - Violations
     *
     * @authenticated
     */
    public function reject(Request $request, string $uuid): JsonResponse
    {
        $request->validate([
            'reason' => 'required|string|max:1000',
        ]);

        $violation = Violation::where('uuid', $uuid)->firstOrFail();

        $this->authorize('review', $violation);

        if ($violation->review_status === 'forwarded') {
            return $this->sendError('Ce PV a déjà été transmis au chauffeur.', [], 422);
        }

        $violation->update([
            'review_status' => 'rejected',
            'rejection_reason' => $request->reason,
            'verified_at' => now(),
            'verified_by' => $request->user()->id,
        ]);

        \App\Services\AuditLogger::log(
            'violation.rejected',
            "Rejet du PV #{$violation->id} ({$violation->fine_amount} €). Motif : {$request->reason}",
            $violation,
            tags: ['pv', 'contravention', 'rejet']
        );

        return $this->sendResponse(
            new ViolationResource($violation->fresh(['ride', 'driver.user'])),
            'PV rejeté.'
        );
    }
}
