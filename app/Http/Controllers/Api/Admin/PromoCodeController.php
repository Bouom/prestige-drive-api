<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\BaseController;
use App\Http\Resources\PromoCodeResource;
use App\Models\PromoCode;
use App\Models\User;
use Illuminate\Http\Request;

class PromoCodeController extends BaseController
{
    /**
     * Display a listing of promo codes.
     */
    public function index(Request $request)
    {
        $query = PromoCode::with(['creator', 'user']);

        // Filter by active status
        if ($request->has('active')) {
            $query->where('is_active', $request->boolean('active'));
        }

        // Search by code or description
        if ($request->has('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('code', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        $promoCodes = $query->orderBy('created_at', 'desc')->paginate(15);

        return $this->sendResponse(
            PromoCodeResource::collection($promoCodes)->response()->getData(true),
            'Codes promo récupérés avec succès.'
        );
    }

    /**
     * Store a newly created promo code.
     */
    public function store(Request $request)
    {
        $request->validate([
            'code' => ['required', 'string', 'max:50', 'unique:promo_codes,code'],
            'description' => ['nullable', 'string', 'max:255'],
            'discounts' => ['required', 'array', 'min:1'],
            'discounts.*.discount_type' => ['required', 'in:percentage,fixed'],
            'discounts.*.discount_value' => ['required', 'numeric', 'min:0'],
            'target_type' => ['required', 'in:company,individual,all,corporate'],
            'service_scope' => ['sometimes', 'in:lcp,vtc,all'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after:start_date'],
            'usage_limit' => ['nullable', 'integer', 'min:1'],

            // Personalised code: when set, only this client may use it.
            'user_uuid' => ['nullable', 'string', 'exists:users,uuid'],
        ]);

        // For now, take the first discount (can be extended later for multiple)
        $firstDiscount = $request->discounts[0];
        $discountType = $firstDiscount['discount_type'];
        $discountValue = $firstDiscount['discount_value'];

        // Validate discount value based on type
        if ($discountType === 'percentage' && $discountValue > 100) {
            return $this->sendError('La réduction en pourcentage ne peut pas dépasser 100 %.', [], 422);
        }

        $promoCode = PromoCode::create([
            'code' => strtoupper($request->code),
            'description' => $request->description,
            'discount_type' => $discountType,
            'discount_value' => $discountValue,
            'target_type' => $request->target_type === 'corporate' ? 'company' : $request->target_type,
            'service_scope' => $request->input('service_scope', 'lcp'),
            'user_id' => $request->filled('user_uuid')
                ? User::where('uuid', $request->user_uuid)->value('id')
                : null,
            'starts_at' => $request->start_date,
            'max_uses' => $request->usage_limit,
            'is_active' => true,
            'expires_at' => $request->end_date,
            'created_by' => auth('api')->id(),
        ]);

        return $this->sendResponse(
            new PromoCodeResource($promoCode->load(['creator', 'user'])),
            'Code promo créé avec succès.',
            201
        );
    }

    /**
     * Display the specified promo code.
     */
    public function show(PromoCode $promoCode)
    {
        return $this->sendResponse(
            new PromoCodeResource($promoCode->load(['creator', 'user'])),
            'Code promo récupéré avec succès.'
        );
    }

    /**
     * Update the specified promo code.
     */
    public function update(Request $request, PromoCode $promoCode)
    {
        $request->validate([
            'description' => ['nullable', 'string', 'max:255'],
            'discount_type' => ['sometimes', 'in:percentage,fixed'],
            'discount_value' => ['sometimes', 'numeric', 'min:0'],
            'target_type' => ['sometimes', 'in:company,individual,all'],
            'service_scope' => ['sometimes', 'in:lcp,vtc,all'],
            'starts_at' => ['nullable', 'date'],
            'max_uses' => ['nullable', 'integer', 'min:1'],
            'expires_at' => ['nullable', 'date'],
        ]);

        // Validate discount value based on type
        if ($request->has('discount_type') || $request->has('discount_value')) {
            $discountType = $request->discount_type ?? $promoCode->discount_type;
            $discountValue = $request->discount_value ?? $promoCode->discount_value;

            if ($discountType === 'percentage' && $discountValue > 100) {
                return $this->sendError('La réduction en pourcentage ne peut pas dépasser 100 %.', [], 422);
            }
        }

        $promoCode->update($request->only([
            'description',
            'discount_type',
            'discount_value',
            'target_type',
            'service_scope',
            'starts_at',
            'max_uses',
            'expires_at',
        ]));

        return $this->sendResponse(
            new PromoCodeResource($promoCode->load(['creator', 'user'])),
            'Code promo mis à jour avec succès.'
        );
    }

    /**
     * Activate the specified promo code.
     */
    public function activate(PromoCode $promoCode)
    {
        $promoCode->update(['is_active' => true]);

        return $this->sendResponse(
            new PromoCodeResource($promoCode->load(['creator', 'user'])),
            'Code promo activé avec succès.'
        );
    }

    /**
     * Deactivate the specified promo code.
     */
    public function deactivate(PromoCode $promoCode)
    {
        $promoCode->update(['is_active' => false]);

        return $this->sendResponse(
            new PromoCodeResource($promoCode->load(['creator', 'user'])),
            'Code promo désactivé avec succès.'
        );
    }

    /**
     * Remove the specified promo code.
     */
    public function destroy(PromoCode $promoCode)
    {
        // Check if promo code has been used
        if ($promoCode->used_count > 0) {
            return $this->sendError('Impossible de supprimer un code promo déjà utilisé.', [], 422);
        }

        $promoCode->delete();

        return $this->sendResponse(null, 'Code promo supprimé avec succès.');
    }
}
