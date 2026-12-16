<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\PromoCode;
use App\Models\User;
use App\Models\VtcBrandSupplement;
use App\Models\VtcCategory;
use App\Models\VtcPricingRule;
use Illuminate\Support\Collection;

/**
 * VTC fare calculation. Kept apart from PricingService so the two service
 * lines can never change each other's prices; the only shared piece is
 * PricingService::commissionFor(), so the LCP/driver split is computed in a
 * single place for both.
 *
 *   fare     = forfait (zone → zone, TTC, ×2 for a return, no round-trip discount)
 *              or max(minimum_fare, (base_fee + km × rate + extra_min × rate_min) × multiplier)
 *   fare    += time / day rule ("globe %", signed)
 *   gross    = fare + brand supplement
 *   subtotal = gross − round-trip discount − best other discount   (floored at minimum_fare)
 *   final    = subtotal + VAT 20 %
 *
 * Distance and duration are the billable route — both legs for a round trip —
 * and are always measured server-side.
 */
class VtcPricingService
{
    private const TAX_RATE = 20.00;

    public function __construct(
        private PricingService $pricingService,
        private VtcFlatRateService $flatRates,
    ) {}

    /**
     * Price every active category for one trip. Categories too small for the
     * party are still returned, flagged unavailable, so the client sees why.
     *
     * @param  array{distance_km: float, duration_minutes: int, legs: int, is_round_trip: bool, passengers: int, luggage: int}  $trip
     * @return array<int, array<string, mixed>>
     */
    public function priceAllCategories(array $trip, ?User $user = null, ?string $discountCode = null, ?string $customerType = null): array
    {
        return VtcCategory::active()->ordered()->with('pricingRule')->get()
            ->map(function (VtcCategory $category) use ($trip, $user, $discountCode, $customerType) {
                $pricing = $this->price($category, $trip, null, $user, $discountCode, $customerType);
                $fits = $category->fits($trip['passengers'], $trip['luggage']);

                return array_merge($pricing, [
                    'available' => $fits,
                    'unavailable_reason' => $fits ? null : 'Capacité insuffisante pour le nombre de passagers ou de bagages.',
                ]);
            })
            ->values()
            ->all();
    }

    /**
     * Price one category, optionally with a brand supplement.
     *
     * @param  array{distance_km: float, duration_minutes: int, legs: int, is_round_trip: bool, pickup?: array, dropoff?: array, stops?: array, scheduled_at?: mixed}  $trip
     */
    public function price(
        VtcCategory $category,
        array $trip,
        ?int $vehicleBrandId = null,
        ?User $user = null,
        ?string $discountCode = null,
        ?string $customerType = null,
    ): array {
        $rule = $category->pricingRule ?? new VtcPricingRule(['multiplier' => 1, 'base_fee' => 0]);

        $distanceKm = (float) $trip['distance_km'];
        $durationMin = (int) $trip['duration_minutes'];
        $legs = max(1, (int) $trip['legs']);

        $ratePerKm = $rule->effectiveRatePerKm();
        $multiplier = (float) ($rule->multiplier ?? 1);
        $minimumFare = $rule->effectiveMinimumFare();
        $includedMinutes = 0;
        $extraMinutes = 0;
        $baseFee = 0.0;
        $distancePrice = 0.0;
        $timePrice = 0.0;
        $minimumFareApplied = false;

        // Forfait first: a direct trip (no étape) between two forfait zones.
        $flatRate = empty($trip['stops']) && isset($trip['pickup'], $trip['dropoff'])
            ? $this->flatRates->match($trip['pickup'], $trip['dropoff'])
            : null;
        $mode = $flatRate ? 'flat_rate' : 'meter';

        if ($flatRate) {
            // Forfaits are TTC; the pipeline below works before VAT.
            $fare = $flatRate->priceFor($category) / (1 + self::TAX_RATE / 100) * $legs;
            $minimumFare = 0.0;
        } else {
            // Each leg carries its own included (free) time, set per category by admin.
            $includedMinutes = $rule->effectiveIncludedMinutes() * $legs;
            $extraMinutes = max(0, $durationMin - $includedMinutes);
            $baseFee = (float) ($rule->base_fee ?? 0);
            $distancePrice = $distanceKm * $ratePerKm;
            $timePrice = $extraMinutes * $rule->effectiveRatePerExtraMinute();
            $fare = ($baseFee + $distancePrice + $timePrice) * $multiplier;
        }

        // Time / day rule ("globe %"), on the pickup time.
        $pickupAt = isset($trip['scheduled_at']) ? \Carbon\Carbon::parse($trip['scheduled_at']) : now();
        $adjustment = $this->flatRates->adjustmentAt($pickupAt, $mode);
        $adjustmentAmount = round($fare * $adjustment['percent'] / 100, 2);
        $fare = max(0, $fare + $adjustmentAmount);

        if (! $flatRate) {
            $minimumFareApplied = $fare < $minimumFare;
            $fare = max($fare, $minimumFare);
        }

        $supplement = $this->brandSupplement($category, $vehicleBrandId);
        $gross = $fare + $supplement['amount'];

        $discounts = [];
        $roundTripDiscount = 0.00;
        // A forfait return is two forfaits, without the round-trip discount.
        if ($trip['is_round_trip'] && ! $flatRate) {
            $percent = (float) config('lcp.vtc.round_trip_discount_percent', 20.0);
            $roundTripDiscount = round($gross * $percent / 100, 2);
            $discounts[] = [
                'source' => 'round_trip_discount',
                'code' => null,
                'type' => 'percentage',
                'value' => $percent,
                'amount' => $roundTripDiscount,
                'description' => "Remise aller-retour ({$percent}%)",
            ];
        }

        $subtotal = max(0, $gross - $roundTripDiscount);

        $best = $this->bestDiscount($subtotal, $user, $discountCode, $customerType);
        if ($best) {
            $discounts[] = $best;
        }

        $subtotalAfterDiscounts = max($minimumFare, $subtotal - ($best['amount'] ?? 0));
        $taxAmount = $subtotalAfterDiscounts * (self::TAX_RATE / 100);
        $finalTotal = $subtotalAfterDiscounts + $taxAmount;

        $commissionRate = $rule->effectiveCommissionRate();
        ['fee' => $platformFee, 'earnings' => $driverEarnings] =
            $this->pricingService->commissionFor(round($finalTotal, 2), $commissionRate);

        return [
            'category_id' => $category->id,
            'category_uuid' => $category->uuid,
            'category_code' => $category->code,
            'category_name' => $category->name,
            'max_passengers' => $category->max_passengers,
            'max_luggage' => $category->max_luggage,
            'is_popular' => $category->is_popular,

            'pricing_mode' => $mode,
            'flat_rate' => $flatRate ? [
                'id' => $flatRate->uuid,
                'label' => $flatRate->label(),
                'one_way_price' => $flatRate->priceFor($category),
                'currency' => $flatRate->currency,
            ] : null,
            'time_adjustment' => $adjustment['percent'] != 0 ? [
                'percent' => $adjustment['percent'],
                'amount' => $adjustmentAmount,
                'rules' => $adjustment['rules'],
            ] : null,

            'distance_km' => round($distanceKm, 2),
            'duration_minutes' => $durationMin,
            'rate_per_km' => $ratePerKm,
            'multiplier' => $multiplier,
            'base_fee' => round($baseFee, 2),
            'distance_price' => round($distancePrice, 2),
            'included_minutes' => $includedMinutes,
            'extra_minutes' => $extraMinutes,
            'time_price' => round($timePrice, 2),
            'minimum_fare' => round($minimumFare, 2),
            'minimum_fare_applied' => $minimumFareApplied,
            'fare' => round($fare, 2),

            'vehicle_brand_id' => $supplement['vehicle_brand_id'],
            'vehicle_brand_name' => $supplement['vehicle_brand_name'],
            'brand_supplement' => round($supplement['amount'], 2),

            'subtotal' => round($gross, 2),
            'discounts' => $discounts,
            'total_discounts' => round(collect($discounts)->sum('amount'), 2),
            'subtotal_after_discounts' => round($subtotalAfterDiscounts, 2),
            'tax_rate' => self::TAX_RATE,
            'tax_amount' => round($taxAmount, 2),
            'final_total' => round($finalTotal, 2),

            // Admin-only figures; stripped by VtcQuoteResource for everyone else.
            'platform_fee_rate' => $commissionRate,
            'platform_fee_amount' => $platformFee,
            'driver_earnings' => $driverEarnings,
        ];
    }

    /**
     * Brands a client may pick in a category, with their supplement.
     *
     * @return Collection<int, VtcBrandSupplement>
     */
    public function brandOptions(VtcCategory $category): Collection
    {
        if (! $category->allows_brand_choice) {
            return collect();
        }

        return $category->brandSupplements()
            ->active()
            ->with('vehicleBrand')
            ->get()
            ->sortBy(fn ($s) => $s->vehicleBrand?->name)
            ->values();
    }

    /**
     * @return array{vehicle_brand_id: ?int, vehicle_brand_name: ?string, amount: float}
     */
    private function brandSupplement(VtcCategory $category, ?int $vehicleBrandId): array
    {
        $none = ['vehicle_brand_id' => null, 'vehicle_brand_name' => null, 'amount' => 0.0];

        if (! $vehicleBrandId || ! $category->allows_brand_choice) {
            return $none;
        }

        $supplement = VtcBrandSupplement::active()
            ->with('vehicleBrand')
            ->where('vtc_category_id', $category->id)
            ->where('vehicle_brand_id', $vehicleBrandId)
            ->first();

        if (! $supplement) {
            return $none;
        }

        return [
            'vehicle_brand_id' => $supplement->vehicle_brand_id,
            'vehicle_brand_name' => $supplement->vehicleBrand?->name,
            'amount' => (float) $supplement->amount,
        ];
    }

    /**
     * Same three sources as the LCP module, same rule: not cumulative, the
     * single largest wins. Promo codes must be scoped to vtc or all.
     */
    private function bestDiscount(float $subtotal, ?User $user, ?string $discountCode, ?string $customerType): ?array
    {
        $candidates = [];

        if ($discountCode) {
            $promoCode = PromoCode::where('code', strtoupper($discountCode))->first();

            if ($promoCode && $promoCode->isApplicableTo($user, $customerType, 'vtc')) {
                $amount = $promoCode->discount_type === 'percentage'
                    ? $subtotal * ($promoCode->discount_value / 100)
                    : min((float) $promoCode->discount_value, $subtotal);

                $candidates[] = [
                    'source' => 'promo_code',
                    'code' => $promoCode->code,
                    'type' => $promoCode->discount_type,
                    'value' => (float) $promoCode->discount_value,
                    'amount' => round($amount, 2),
                    'description' => $promoCode->description,
                ];
            }
        }

        if ($user && $user->discount_percentage > 0) {
            $candidates[] = [
                'source' => 'client_discount',
                'code' => null,
                'type' => 'percentage',
                'value' => (float) $user->discount_percentage,
                'amount' => round($subtotal * ((float) $user->discount_percentage / 100), 2),
                'description' => 'Remise client',
            ];
        }

        $globalDiscount = (float) AppSetting::where('key', 'global_discount_percentage')->value('value');
        if ($globalDiscount > 0) {
            $candidates[] = [
                'source' => 'global_discount',
                'code' => null,
                'type' => 'percentage',
                'value' => $globalDiscount,
                'amount' => round($subtotal * ($globalDiscount / 100), 2),
                'description' => 'Remise générale',
            ];
        }

        return collect($candidates)->sortByDesc('amount')->first();
    }
}
