<?php

namespace App\Http\Controllers\Api\Admin\Vtc;

use App\Http\Controllers\Api\BaseController;
use App\Http\Resources\VtcQuoteResource;
use App\Models\VtcQuote;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class VtcQuoteAdminController extends BaseController
{
    /**
     * Every VTC simulation — leads to re-contact (email + phone always present).
     *
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $quotes = VtcQuote::with(['user', 'selectedCategory', 'selectedBrand'])
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = '%'.$request->search.'%';
                $q->where(fn ($w) => $w->where('email', 'like', $term)
                    ->orWhere('phone', 'like', $term)
                    ->orWhere('pickup_address', 'like', $term)
                    ->orWhere('dropoff_address', 'like', $term));
            })
            ->when($request->filled('ride_type'), fn ($q) => $q->where('ride_type', $request->ride_type))
            ->when($request->boolean('selected_only'), fn ($q) => $q->whereNotNull('selected_vtc_category_id'))
            ->latest()
            ->paginate($request->input('per_page', 20));

        return VtcQuoteResource::collection($quotes);
    }

    /**
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function show(string $uuid): JsonResponse
    {
        $quote = VtcQuote::with(['user', 'selectedCategory', 'selectedBrand'])->where('uuid', $uuid)->firstOrFail();

        return $this->sendResponse(new VtcQuoteResource($quote), 'Simulation VTC récupérée avec succès.');
    }
}
