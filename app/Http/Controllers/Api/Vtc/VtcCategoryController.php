<?php

namespace App\Http\Controllers\Api\Vtc;

use App\Http\Controllers\Api\BaseController;
use App\Http\Resources\VtcCategoryResource;
use App\Models\VtcCategory;
use App\Services\VtcDispatchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VtcCategoryController extends BaseController
{
    /**
     * Whether the VTC module is open. Never gated, so the frontend can decide
     * to show or hide every VTC entry point.
     *
     * @tags VTC
     *
     * @unauthenticated
     */
    public function status(): JsonResponse
    {
        return $this->sendResponse([
            'enabled' => (bool) config('lcp.vtc.enabled'),
            'provider_onboarding_open' => (bool) config('lcp.vtc.enabled') || (bool) config('lcp.vtc.provider_onboarding_open'),
            'immediate_max_hours' => (int) config('lcp.vtc.immediate_max_hours', 3),
            'round_trip_discount_percent' => (float) config('lcp.vtc.round_trip_discount_percent', 20),
            'phones' => config('lcp.company.phones', []),
            'mad_email' => config('lcp.vtc.mad_email'),
        ], 'Statut du service VTC.');
    }

    /**
     * Approximate positions of online drivers around a point (client map).
     * Snapped to ~500 m, no identity.
     *
     * @tags VTC
     *
     * @unauthenticated
     */
    public function nearbyDrivers(Request $request, VtcDispatchService $dispatch): JsonResponse
    {
        $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
        ]);

        return $this->sendResponse(
            $dispatch->nearbyDrivers((float) $request->latitude, (float) $request->longitude),
            'Chauffeurs à proximité.'
        );
    }

    /**
     * Active VTC categories with the brands a client may choose.
     *
     * @tags VTC
     *
     * @unauthenticated
     */
    public function index(): JsonResponse
    {
        $categories = VtcCategory::active()
            ->ordered()
            ->with(['brandSupplements.vehicleBrand'])
            ->get();

        return $this->sendResponse(
            VtcCategoryResource::collection($categories),
            'Catégories VTC récupérées avec succès.'
        );
    }
}
