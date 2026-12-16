<?php

namespace App\Http\Controllers\Api\Admin\Vtc;

use App\Http\Controllers\Api\BaseController;
use App\Http\Resources\VtcMadRequestResource;
use App\Models\VtcMadRequest;
use App\Services\AuditLogger;
use App\Services\VtcMadService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * "Courses de mise à disposition" box of the admin (vtc_spec.md §4.6).
 */
class VtcMadAdminController extends BaseController
{
    public function __construct(private VtcMadService $mad) {}

    /**
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        return VtcMadRequestResource::collection(
            VtcMadRequest::with(['category', 'stops', 'ride'])
                ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
                ->when($request->filled('search'), function ($q) use ($request) {
                    $term = '%'.$request->search.'%';
                    $q->where(fn ($w) => $w->where('reference', 'like', $term)->orWhere('email', 'like', $term)
                        ->orWhere('contact_name', 'like', $term)->orWhere('phone', 'like', $term));
                })
                ->orderByRaw("FIELD(status, 'new', 'quoted', 'accepted', 'declined', 'cancelled')")
                ->latest()
                ->paginate($request->input('per_page', 20))
        );
    }

    /**
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function show(string $uuid): JsonResponse
    {
        return $this->sendResponse(
            new VtcMadRequestResource(VtcMadRequest::with(['category', 'stops', 'ride'])->where('uuid', $uuid)->firstOrFail()),
            'Demande de mise à disposition.'
        );
    }

    /**
     * Send the price (TTC) to the client.
     *
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function quote(Request $request, string $uuid): JsonResponse
    {
        $request->validate(['price' => 'required|numeric|min:1|max:1000000', 'message' => 'nullable|string|max:2000']);
        $mad = VtcMadRequest::where('uuid', $uuid)->firstOrFail();

        try {
            $this->mad->quote($mad, (float) $request->price, $request->message, $request->user());
        } catch (DomainException $e) {
            return $this->sendError($e->getMessage(), [], 422);
        }

        AuditLogger::log('vtc.mad.quoted', "Devis {$mad->reference} : {$request->price} €", $mad, tags: ['vtc', 'mad']);

        return $this->show($uuid);
    }

    /**
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function decline(Request $request, string $uuid): JsonResponse
    {
        $request->validate(['reason' => 'required|string|min:3|max:1000']);
        $this->mad->decline(VtcMadRequest::where('uuid', $uuid)->firstOrFail(), $request->reason);

        return $this->show($uuid);
    }

    /**
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function notes(Request $request, string $uuid): JsonResponse
    {
        $request->validate(['admin_notes' => 'nullable|string|max:5000']);
        VtcMadRequest::where('uuid', $uuid)->firstOrFail()->update(['admin_notes' => $request->admin_notes]);

        return $this->show($uuid);
    }
}
