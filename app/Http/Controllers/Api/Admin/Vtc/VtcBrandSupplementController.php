<?php

namespace App\Http\Controllers\Api\Admin\Vtc;

use App\Http\Controllers\Api\BaseController;
use App\Models\VtcBrandSupplement;
use App\Models\VtcCategory;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VtcBrandSupplementController extends BaseController
{
    /**
     * Add (or replace) the supplement for a brand in a category.
     *
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => ['required', 'string', 'exists:vtc_categories,uuid'],
            'vehicle_brand_id' => ['required', 'integer', 'exists:vehicle_brands,id'],
            'amount' => ['required', 'numeric', 'min:0', 'max:9999'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $category = VtcCategory::where('uuid', $validated['category_id'])->firstOrFail();

        $supplement = VtcBrandSupplement::updateOrCreate(
            ['vtc_category_id' => $category->id, 'vehicle_brand_id' => $validated['vehicle_brand_id']],
            ['amount' => $validated['amount'], 'is_active' => $validated['is_active'] ?? true]
        );

        AuditLogger::log('vtc.supplement.saved', "Supplément marque VTC ({$category->name})", $supplement, newValues: $validated, tags: ['vtc', 'pricing']);

        return $this->sendResponse($this->present($supplement), 'Supplément enregistré avec succès.');
    }

    /**
     * Change a supplement's amount or switch it on/off.
     *
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $supplement = VtcBrandSupplement::findOrFail($id);

        $validated = $request->validate([
            'amount' => ['sometimes', 'numeric', 'min:0', 'max:9999'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $old = $supplement->only(array_keys($validated));
        $supplement->update($validated);

        AuditLogger::log('vtc.supplement.updated', 'Modification d\'un supplément marque VTC', $supplement, $old, $validated, tags: ['vtc', 'pricing']);

        return $this->sendResponse($this->present($supplement), 'Supplément mis à jour avec succès.');
    }

    /**
     * Remove a brand from a category's choices.
     *
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function destroy(int $id): JsonResponse
    {
        $supplement = VtcBrandSupplement::findOrFail($id);
        $supplement->delete();

        AuditLogger::log('vtc.supplement.deleted', 'Suppression d\'un supplément marque VTC', $supplement, $supplement->toArray(), tags: ['vtc', 'pricing']);

        return $this->sendResponse(null, 'Supplément supprimé avec succès.');
    }

    private function present(VtcBrandSupplement $supplement): array
    {
        $supplement->loadMissing(['vehicleBrand', 'category']);

        return [
            'id' => $supplement->id,
            'category_id' => $supplement->category?->uuid,
            'vehicle_brand_id' => $supplement->vehicle_brand_id,
            'vehicle_brand_name' => $supplement->vehicleBrand?->name,
            'amount' => (float) $supplement->amount,
            'is_active' => $supplement->is_active,
        ];
    }
}
