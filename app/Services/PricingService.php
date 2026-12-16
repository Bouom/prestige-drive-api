<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\PricingRule;
use App\Models\PricingSnapshot;
use App\Models\Prix;
use App\Models\PromoCode;
use App\Models\RetourChauffeur;
use App\Models\Ride;
use App\Models\User;

class PricingService
{
    /**
     * Calculate pricing for a ride.
     */
    public function calculate(
        float $distanceKm,
        bool $isRoundTrip = false,
        ?int $tripTypeId = null,
        array $options = [],
        ?User $user = null
    ): array {
        // Get active per-km rate from prix table (or custom override if specified)
        $baseRatePerKm = isset($options['custom_rate_per_km']) && $options['custom_rate_per_km'] !== null
            ? (float) $options['custom_rate_per_km']
            : Prix::getActiveRate();

        // Get active return fee from retour_chauffeur table (or custom override if specified)
        $returnFeeBase = isset($options['custom_return_fee']) && $options['custom_return_fee'] !== null
            ? (float) $options['custom_return_fee']
            : RetourChauffeur::getActiveFee();

        // Get active pricing rule for additional parameters (commission, minimum fare, etc.)
        $pricingRule = PricingRule::where('is_active', true)
            ->where('valid_from', '<=', now())
            ->where(function ($query) {
                $query->whereNull('valid_until')
                    ->orWhere('valid_until', '>=', now());
            })
            ->when($tripTypeId, function ($query) use ($tripTypeId) {
                $query->where('trip_type_id', $tripTypeId);
            })
            ->orderBy('created_at', 'desc')
            ->first();

        $minimumFare = $pricingRule?->minimum_fare ?? (float) config('lcp.ride.minimum_fare', 10.00);
        $platformCommissionRate = $pricingRule?->platform_commission_rate ?? (float) config('lcp.ride.commission_rate', 15.00);

        // Calculate base price
        $basePrice = $distanceKm * $baseRatePerKm;

        // Return fee: included for all trips (for round trips, included before round-trip discount)
        $returnFee = $returnFeeBase;

        // Base with return fee
        $baseWithReturn = $basePrice + $returnFee;

        // Round-trip discount (20% on distance * 2 * rate + return fee)
        $roundTripDiscount = 0.00;
        $discounts = [];
        if ($isRoundTrip) {
            $roundTripDiscount = round($baseWithReturn * 0.20, 2);
            $discounts[] = [
                'source' => 'round_trip_discount',
                'code' => null,
                'type' => 'percentage',
                'value' => 20.00,
                'target_type' => null,
                'amount' => $roundTripDiscount,
                'description' => 'Remise aller-retour (20%)',
            ];
        }

        $baseAfterRoundTrip = max(0, $baseWithReturn - $roundTripDiscount);

        // Apply distance tier surcharges and options
        $surcharges = [];
        $totalSurcharges = 0.00;

        // Long distance surcharge (>= 700km)
        if ($distanceKm >= 700) {
            $longDistanceSurcharge = $basePrice * 0.25; // 25% surcharge
            $surcharges[] = [
                'type' => 'long_distance',
                'description' => 'Long distance surcharge (>= 700km)',
                'amount' => $longDistanceSurcharge,
            ];
            $totalSurcharges += $longDistanceSurcharge;
        }

        // Additional surcharge for very long round trips (>= 1400km)
        if ($isRoundTrip && $distanceKm >= 1400) {
            $roundTripSurcharge = $basePrice * 0.50;
            $surcharges[] = [
                'type' => 'very_long_round_trip',
                'description' => 'Supplément aller-retour très longue distance',
                'amount' => $roundTripSurcharge,
            ];
            $totalSurcharges += $roundTripSurcharge;
        }

        // Gross subtotal before discounts
        $grossSubtotal = $baseWithReturn + $totalSurcharges;

        // Subtotal after round-trip discount + surcharges
        $subtotal = $baseAfterRoundTrip + $totalSurcharges;

        // Apply additional discounts.
        //
        // Sources: direct manual remise, promo code, client standing percentage, global percentage.
        $candidates = [];

        // 0. Direct manual remise (e.g. from admin simulation)
        if (isset($options['custom_discount_amount']) && (float) $options['custom_discount_amount'] > 0) {
            $discountVal = min((float) $options['custom_discount_amount'], $subtotal);
            $authorizedBy = $options['discount_authorized_by'] ?? null;
            $candidates[] = [
                'source' => 'custom_discount',
                'code' => null,
                'type' => 'fixed',
                'value' => (float) $options['custom_discount_amount'],
                'target_type' => null,
                'amount' => round($discountVal, 2),
                'description' => 'Remise commerciale'.($authorizedBy ? " (Autorisée par : {$authorizedBy})" : ''),
                'authorized_by' => $authorizedBy,
            ];
        }

        // 1. Promo code, when one was entered and applies to this client.
        if (! empty($options['discount_code'])) {
            $promoCode = PromoCode::where('code', strtoupper($options['discount_code']))->first();
            $customerType = $options['customer_type'] ?? null;

            if ($promoCode && $promoCode->isApplicableTo($user, $customerType)) {
                $amount = $promoCode->discount_type === 'percentage'
                    ? $subtotal * ($promoCode->discount_value / 100)
                    : min($promoCode->discount_value, $subtotal);

                $candidates[] = [
                    'source' => 'promo_code',
                    'code' => $promoCode->code,
                    'type' => $promoCode->discount_type,
                    'value' => (float) $promoCode->discount_value,
                    'target_type' => $promoCode->target_type,
                    'amount' => round($amount, 2),
                    'description' => $promoCode->description,
                ];
            }
        }

        // 2. Standing percentage on this client's account.
        if ($user && $user->discount_percentage > 0) {
            $candidates[] = [
                'source' => 'client_discount',
                'code' => null,
                'type' => 'percentage',
                'value' => (float) $user->discount_percentage,
                'target_type' => null,
                'amount' => round($subtotal * ((float) $user->discount_percentage / 100), 2),
                'description' => 'Remise client',
            ];
        }

        // 3. Global percentage applied to every client.
        $globalDiscount = (float) AppSetting::where('key', 'global_discount_percentage')->value('value');

        if ($globalDiscount > 0) {
            $candidates[] = [
                'source' => 'global_discount',
                'code' => null,
                'type' => 'percentage',
                'value' => $globalDiscount,
                'target_type' => null,
                'amount' => round($subtotal * ($globalDiscount / 100), 2),
                'description' => 'Remise générale',
            ];
        }

        $best = collect($candidates)->sortByDesc('amount')->first();
        if ($best) {
            $discounts[] = $best;
        }

        $totalDiscounts = round(collect($discounts)->sum('amount'), 2);
        $additionalDiscountAmount = $best ? (float) $best['amount'] : 0.00;
        $subtotalAfterDiscounts = max(0, $subtotal - $additionalDiscountAmount);

        // Apply minimum fare
        if ($subtotalAfterDiscounts < $minimumFare) {
            $subtotalAfterDiscounts = $minimumFare;
        }

        // Calculate VAT (20% in France)
        $taxRate = 20.00;
        $taxAmount = $subtotalAfterDiscounts * ($taxRate / 100);

        // What the client actually pays
        $finalTotal = $subtotalAfterDiscounts + $taxAmount;

        // LCP's commission is a share of the price the client pays — one
        // third of it — not of the pre-VAT subtotal. The driver keeps the
        // rest. Both figures come from commissionFor() so that this and
        // RideController agree on every ride.
        ['fee' => $platformFeeAmount, 'earnings' => $driverEarnings] =
            $this->commissionFor($finalTotal, $platformCommissionRate);

        return [
            'distance_km' => $distanceKm,
            'base_rate_per_km' => $baseRatePerKm,
            'base_price' => round($basePrice, 2),
            'surcharges' => $surcharges,
            'total_surcharges' => round($totalSurcharges, 2),
            'return_fee' => round($returnFee, 2),
            'round_trip_discount' => round($roundTripDiscount, 2),
            'subtotal' => round($grossSubtotal, 2),
            'subtotal_after_discounts' => round($subtotalAfterDiscounts, 2),
            'discounts' => $discounts,
            'total_discounts' => round($totalDiscounts, 2),
            'discount_authorized_by' => $options['discount_authorized_by'] ?? null,
            'platform_fee_rate' => $platformCommissionRate,
            'platform_fee_amount' => round($platformFeeAmount, 2),
            'tax_rate' => $taxRate,
            'tax_amount' => round($taxAmount, 2),
            'final_total' => round($finalTotal, 2),
            'driver_earnings' => round($driverEarnings, 2),
            'pricing_rule_id' => $pricingRule?->id,
            'pricing_rule_version' => $pricingRule?->version,
        ];
    }

    /**
     * Split what the client pays between LCP and the driver.
     *
     * The single place this split is computed. LCP takes one third of the
     * fare the client pays, the driver keeps two thirds — the rate is a
     * percentage so a PricingRule can override it per trip type.
     *
     * @param  float  $clientPaidTotal  The ride's final price
     * @param  float|null  $rate  Percentage; falls back to the active rule, then config
     * @return array{fee: float, earnings: float, rate: float}
     */
    public function commissionFor(float $clientPaidTotal, ?float $rate = null): array
    {
        $rate ??= (float) config('lcp.ride.commission_rate', 33.33);

        $fee = round($clientPaidTotal * ($rate / 100), 2);

        return [
            'fee' => $fee,
            'earnings' => round($clientPaidTotal - $fee, 2),
            'rate' => $rate,
        ];
    }

    /**
     * Create pricing snapshot for a ride.
     */
    public function createSnapshot(Ride $ride, array $pricingData): ?PricingSnapshot
    {
        // pricing_snapshots.pricing_rule_id is a non-nullable foreign key,
        // so there is nothing to snapshot when the price was derived from
        // config defaults rather than a PricingRule row. An audit record is
        // never worth failing a booking over.
        if (empty($pricingData['pricing_rule_id'])) {
            return null;
        }

        return PricingSnapshot::create([
            'ride_id' => $ride->id,
            'pricing_rule_id' => $pricingData['pricing_rule_id'],
            'pricing_rule_version' => $pricingData['pricing_rule_version'],
            'distance_km' => $pricingData['distance_km'],
            'base_rate_per_km' => $pricingData['base_rate_per_km'],
            'base_calculation' => [
                'distance' => $pricingData['distance_km'],
                'rate' => $pricingData['base_rate_per_km'],
                'subtotal' => $pricingData['base_price'],
            ],
            'surcharges' => $pricingData['surcharges'],
            'discounts' => $pricingData['discounts'],
            'return_fee' => $pricingData['return_fee'],
            'platform_fee_rate' => $pricingData['platform_fee_rate'],
            'platform_fee_amount' => $pricingData['platform_fee_amount'],
            'subtotal' => $pricingData['subtotal'],
            'total_surcharges' => $pricingData['total_surcharges'],
            'total_discounts' => $pricingData['total_discounts'],
            'tax_rate' => $pricingData['tax_rate'],
            'tax_amount' => $pricingData['tax_amount'],
            'final_total' => $pricingData['final_total'],
        ]);
    }
}
