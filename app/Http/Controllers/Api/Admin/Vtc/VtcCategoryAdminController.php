<?php

namespace App\Http\Controllers\Api\Admin\Vtc;

use App\Http\Controllers\Api\BaseController;
use App\Http\Resources\VtcCategoryResource;
use App\Models\VtcCategory;
use App\Models\VtcPricingRule;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class VtcCategoryAdminController extends BaseController
{
    /**
     * All VTC categories (active or not) with pricing and brand supplements.
     *
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function index(): JsonResponse
    {
        $categories = VtcCategory::ordered()
            ->with(['pricingRule', 'brandSupplements.vehicleBrand'])
            ->get();

        return $this->sendResponse(
            VtcCategoryResource::collection($categories),
            'Catégories VTC récupérées avec succès.'
        );
    }

    /**
     * Create a VTC category (with a default pricing rule following the platform values).
     *
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules(creating: true));

        $category = DB::transaction(function () use ($validated) {
            $category = VtcCategory::create($validated);
            VtcPricingRule::create([
                'vtc_category_id' => $category->id,
                'multiplier' => 1.00,
                'updated_by' => auth()->id(),
            ]);

            return $category;
        });

        AuditLogger::log('vtc.category.created', "Création de la catégorie VTC {$category->name}", $category, newValues: $validated, tags: ['vtc', 'pricing']);

        return $this->sendResponse(
            new VtcCategoryResource($category->load(['pricingRule', 'brandSupplements.vehicleBrand'])),
            'Catégorie VTC créée avec succès.'
        );
    }

    /**
     * Update a category's description, capacity and flags.
     *
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function update(Request $request, string $uuid): JsonResponse
    {
        $category = VtcCategory::where('uuid', $uuid)->firstOrFail();
        $validated = $request->validate($this->rules(creating: false, ignoreId: $category->id));

        $old = $category->only(array_keys($validated));
        $category->update($validated);

        AuditLogger::log('vtc.category.updated', "Modification de la catégorie VTC {$category->name}", $category, $old, $validated, tags: ['vtc', 'pricing']);

        return $this->sendResponse(
            new VtcCategoryResource($category->fresh(['pricingRule', 'brandSupplements.vehicleBrand'])),
            'Catégorie VTC mise à jour avec succès.'
        );
    }

    /**
     * Update a category's pricing rule. Leave a field null to follow the
     * platform value (active Prix rate, configured minimum fare, commission…).
     *
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function updatePricing(Request $request, string $uuid): JsonResponse
    {
        $category = VtcCategory::where('uuid', $uuid)->firstOrFail();

        $validated = $request->validate([
            'multiplier' => ['required', 'numeric', 'min:0.1', 'max:10'],
            'base_fee' => ['sometimes', 'numeric', 'min:0', 'max:9999'],
            'rate_per_km' => ['nullable', 'numeric', 'min:0.01', 'max:999'],
            'minimum_fare' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'included_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'rate_per_extra_minute' => ['nullable', 'numeric', 'min:0', 'max:99'],
            'commission_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        $rule = VtcPricingRule::firstOrNew(['vtc_category_id' => $category->id]);
        $old = $rule->exists ? $rule->only(array_keys($validated)) : null;

        $rule->fill(array_merge($validated, ['updated_by' => auth()->id()]))->save();

        AuditLogger::log('vtc.pricing.updated', "Modification du tarif VTC {$category->name}", $rule, $old, $validated, tags: ['vtc', 'pricing']);

        return $this->sendResponse(
            new VtcCategoryResource($category->fresh(['pricingRule', 'brandSupplements.vehicleBrand'])),
            'Tarification VTC mise à jour avec succès.'
        );
    }

    private function rules(bool $creating, ?int $ignoreId = null): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'code' => [$required, 'string', 'max:50', 'alpha_dash', 'unique:vtc_categories,code'.($ignoreId ? ",{$ignoreId}" : '')],
            'name' => [$required, 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:255'],
            'max_passengers' => [$required, 'integer', 'min:1', 'max:20'],
            'max_luggage' => [$required, 'integer', 'min:0', 'max:30'],
            'image_url' => ['nullable', 'string', 'max:500'],
            'is_electric_only' => ['sometimes', 'boolean'],
            'allows_brand_choice' => ['sometimes', 'boolean'],
            'allows_mise_a_disposition' => ['sometimes', 'boolean'],
            'is_popular' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
        ];
    }
}
