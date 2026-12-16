<?php

namespace App\Http\Controllers\Api\Admin\Vtc;

use App\Http\Controllers\Api\BaseController;
use App\Http\Resources\VtcProviderResource;
use App\Models\Document;
use App\Models\VtcCategory;
use App\Models\VtcProviderProfile;
use App\Models\VtcVehicleProfile;
use App\Services\AuditLogger;
use App\Services\DocumentComplianceService;
use App\Services\VtcProviderService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin verification of VTC providers and vehicles: one checkbox per
 * document, then activation with the categories the provider may serve.
 */
class VtcProviderAdminController extends BaseController
{
    public function __construct(private VtcProviderService $providers) {}

    /**
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function index(Request $request): JsonResponse
    {
        $providers = VtcProviderProfile::with(['driverProfile.user', 'company', 'categories'])
            ->withCount(['vehicles', 'vehicles as vehicles_to_review_count' => fn ($q) => $q->where('status', 'pending_review')])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('provider_type'), fn ($q) => $q->where('provider_type', $request->provider_type))
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = '%'.$request->search.'%';
                $q->where(fn ($w) => $w->where('legal_name', 'like', $term)
                    ->orWhere('siret', 'like', $term)
                    ->orWhereHas('driverProfile.user', fn ($u) => $u->where('last_name', 'like', $term)->orWhere('email', 'like', $term))
                    ->orWhereHas('company', fn ($c) => $c->where('legal_name', 'like', $term)));
            })
            // Dossiers waiting for a decision first.
            ->orderByRaw("FIELD(status, 'under_review', 'draft', 'rejected', 'blocked', 'active')")
            ->latest('submitted_at')
            ->paginate($request->input('per_page', 20));

        return response()->json([
            'data' => $providers->getCollection()->map(fn ($p) => array_merge(
                (new VtcProviderResource($p))->resolve($request),
                ['vehicles_count' => $p->vehicles_count, 'vehicles_to_review_count' => $p->vehicles_to_review_count]
            )),
            'meta' => [
                'current_page' => $providers->currentPage(),
                'last_page' => $providers->lastPage(),
                'total' => $providers->total(),
            ],
        ]);
    }

    /**
     * Full dossier with the document checklist.
     *
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function show(string $uuid): JsonResponse
    {
        return $this->sendResponse($this->dossier($uuid), 'Dossier prestataire VTC.');
    }

    /**
     * Approve or refuse one document (the checkbox of the spec).
     *
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function reviewDocument(Request $request, string $documentUuid): JsonResponse
    {
        $request->validate([
            'decision' => 'required|in:approve,reject',
            'reason' => 'required_if:decision,reject|nullable|string|max:500',
        ]);

        $document = Document::with('documentType')->where('uuid', $documentUuid)->firstOrFail();
        $this->providers->reviewDocument($document, $request->decision === 'approve', $request->reason, $request->user());

        // An approved replacement lifts an automatic expiry block at once.
        if ($request->decision === 'approve') {
            $this->reevaluateOwner($document);
        }

        AuditLogger::log(
            'vtc.document.'.($request->decision === 'approve' ? 'approved' : 'rejected'),
            'Document VTC « '.$document->documentType?->display_name.' » '.($request->decision === 'approve' ? 'validé' : 'refusé'),
            $document,
            tags: ['vtc', 'verification']
        );

        return $this->sendResponse(null, $request->decision === 'approve' ? 'Document validé.' : 'Document refusé.');
    }

    /**
     * Activate with the categories of rides the provider may take.
     *
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function activate(Request $request, string $uuid): JsonResponse
    {
        $request->validate(['category_ids' => 'required|array|min:1', 'category_ids.*' => 'string|exists:vtc_categories,uuid']);
        $provider = VtcProviderProfile::where('uuid', $uuid)->firstOrFail();

        try {
            $this->providers->activate($provider, $this->categoryIds($request->category_ids), $request->user());
        } catch (DomainException $e) {
            return $this->sendError($e->getMessage(), [], 422);
        }

        AuditLogger::log('vtc.provider.activated', 'Activation du prestataire VTC '.$provider->displayName(), $provider, tags: ['vtc', 'verification']);

        return $this->sendResponse($this->dossier($uuid), 'Prestataire activé.');
    }

    /**
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function reject(Request $request, string $uuid): JsonResponse
    {
        $request->validate(['reason' => 'required|string|min:3|max:1000']);
        $provider = VtcProviderProfile::where('uuid', $uuid)->firstOrFail();
        $this->providers->reject($provider, $request->reason, $request->user());

        AuditLogger::log('vtc.provider.rejected', 'Refus du dossier VTC '.$provider->displayName(), $provider, tags: ['vtc', 'verification']);

        return $this->sendResponse($this->dossier($uuid), 'Dossier refusé.');
    }

    /**
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function block(Request $request, string $uuid): JsonResponse
    {
        $request->validate(['reason' => 'required|string|min:3|max:1000']);
        $provider = VtcProviderProfile::where('uuid', $uuid)->firstOrFail();
        $this->providers->block($provider, $request->reason);

        AuditLogger::log('vtc.provider.blocked', 'Blocage du prestataire VTC '.$provider->displayName(), $provider, tags: ['vtc', 'verification']);

        return $this->sendResponse($this->dossier($uuid), 'Prestataire bloqué.');
    }

    /**
     * Change the allowed categories of an active provider.
     *
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function updateCategories(Request $request, string $uuid): JsonResponse
    {
        $request->validate(['category_ids' => 'present|array', 'category_ids.*' => 'string|exists:vtc_categories,uuid']);
        $provider = VtcProviderProfile::where('uuid', $uuid)->firstOrFail();
        $provider->categories()->sync($this->categoryIds($request->category_ids));

        return $this->sendResponse($this->dossier($uuid), 'Catégories mises à jour.');
    }

    // ----------------------------------------------------------- Vehicles

    /**
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function validateVehicle(Request $request, string $uuid): JsonResponse
    {
        $request->validate(['category_ids' => 'required|array|min:1', 'category_ids.*' => 'string|exists:vtc_categories,uuid']);
        $vehicle = VtcVehicleProfile::with(['provider', 'vehicle'])->where('uuid', $uuid)->firstOrFail();

        try {
            $this->providers->validateVehicle($vehicle, $this->categoryIds($request->category_ids), $request->user());
        } catch (DomainException $e) {
            return $this->sendError($e->getMessage(), [], 422);
        }

        AuditLogger::log('vtc.vehicle.validated', 'Validation du véhicule VTC '.$vehicle->vehicle?->license_plate, $vehicle, tags: ['vtc', 'verification']);

        return $this->sendResponse($this->dossier($vehicle->provider->uuid), 'Véhicule validé.');
    }

    /**
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function rejectVehicle(Request $request, string $uuid): JsonResponse
    {
        $request->validate(['reason' => 'required|string|min:3|max:1000', 'block' => 'sometimes|boolean']);
        $vehicle = VtcVehicleProfile::with(['provider', 'vehicle'])->where('uuid', $uuid)->firstOrFail();

        $request->boolean('block')
            ? $this->providers->blockVehicle($vehicle, $request->reason)
            : $this->providers->rejectVehicle($vehicle, $request->reason);

        return $this->sendResponse($this->dossier($vehicle->provider->uuid), $request->boolean('block') ? 'Véhicule bloqué.' : 'Véhicule refusé.');
    }

    private function reevaluateOwner(Document $document): void
    {
        $compliance = app(DocumentComplianceService::class);
        $owner = $document->documentable;

        $subjects = match (true) {
            $owner instanceof VtcProviderProfile, $owner instanceof VtcVehicleProfile => [$owner],
            $owner instanceof \App\Models\VtcCompanyAssociate => [$owner->provider],
            $owner instanceof \App\Models\DriverProfile => [$owner, VtcProviderProfile::where('driver_profile_id', $owner->id)->first()],
            default => [],
        };

        foreach (array_filter($subjects) as $subject) {
            $compliance->evaluate($subject->fresh());
        }
    }

    private function dossier(string $uuid): VtcProviderResource
    {
        $provider = VtcProviderProfile::with(['driverProfile.user', 'company', 'categories', 'associates', 'vehicles.vehicle.vehicleModel.vehicleBrand', 'vehicles.categories'])
            ->where('uuid', $uuid)
            ->firstOrFail();

        return new VtcProviderResource($provider, detailed: true);
    }

    /**
     * @param  string[]  $uuids
     * @return int[]
     */
    private function categoryIds(array $uuids): array
    {
        return VtcCategory::whereIn('uuid', $uuids)->pluck('id')->all();
    }
}
