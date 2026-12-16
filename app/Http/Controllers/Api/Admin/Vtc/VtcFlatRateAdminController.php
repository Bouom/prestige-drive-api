<?php

namespace App\Http\Controllers\Api\Admin\Vtc;

use App\Http\Controllers\Api\BaseController;
use App\Models\VtcCategory;
use App\Models\VtcFlatRate;
use App\Models\VtcPriceAdjustment;
use App\Models\VtcZone;
use App\Services\AuditLogger;
use App\Services\LocationService;
use App\Services\VtcFlatRateService;
use App\Services\VtcPricingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * "Forfaits" admin page: zones (postal codes or point + radius), fixed
 * prices between zones, time / day rules ("globe %"), and a tester.
 */
class VtcFlatRateAdminController extends BaseController
{
    /**
     * Everything the page shows, in one call.
     *
     * @tags Admin - VTC Forfaits
     *
     * @authenticated
     */
    public function index(): JsonResponse
    {
        return $this->sendResponse([
            'zones' => VtcZone::orderBy('sort_order')->orderBy('name')->get()->map(fn ($z) => $this->zone($z)),
            'flat_rates' => VtcFlatRate::with(['origin', 'destination'])->get()
                ->sortBy(fn ($r) => [$r->origin?->sort_order, $r->origin?->name, $r->destination?->name])
                ->values()
                ->map(fn ($r) => $this->flatRate($r)),
            'adjustments' => VtcPriceAdjustment::orderBy('name')->get()->map(fn ($a) => $this->adjustment($a)),
            'categories' => VtcCategory::ordered()->with('pricingRule')->get()->map(fn ($c) => [
                'code' => $c->code, 'name' => $c->name, 'multiplier' => (float) ($c->pricingRule?->multiplier ?? 1),
            ]),
        ], 'Forfaits VTC.');
    }

    // ------------------------------------------------------------ Zones

    /**
     * @tags Admin - VTC Forfaits
     *
     * @authenticated
     */
    public function storeZone(Request $request): JsonResponse
    {
        $zone = VtcZone::create($this->zoneData($request));
        AuditLogger::log('vtc.zone.created', "Zone forfait {$zone->name}", $zone, tags: ['vtc', 'pricing']);

        return $this->index();
    }

    /**
     * @tags Admin - VTC Forfaits
     *
     * @authenticated
     */
    public function updateZone(Request $request, string $uuid): JsonResponse
    {
        $zone = VtcZone::where('uuid', $uuid)->firstOrFail();
        $zone->update($this->zoneData($request, $zone));
        AuditLogger::log('vtc.zone.updated', "Zone forfait {$zone->name}", $zone, tags: ['vtc', 'pricing']);

        return $this->index();
    }

    /**
     * Deleting a zone deletes its forfaits.
     *
     * @tags Admin - VTC Forfaits
     *
     * @authenticated
     */
    public function destroyZone(string $uuid): JsonResponse
    {
        $zone = VtcZone::where('uuid', $uuid)->firstOrFail();
        AuditLogger::log('vtc.zone.deleted', "Suppression de la zone forfait {$zone->name}", $zone, $zone->toArray(), tags: ['vtc', 'pricing']);
        $zone->delete();

        return $this->index();
    }

    // -------------------------------------------------------- Forfaits

    /**
     * @tags Admin - VTC Forfaits
     *
     * @authenticated
     */
    public function storeFlatRate(Request $request): JsonResponse
    {
        $data = $this->flatRateData($request);

        if (VtcFlatRate::where('origin_zone_id', $data['origin_zone_id'])->where('destination_zone_id', $data['destination_zone_id'])->exists()) {
            return $this->sendError('Ce forfait existe déjà : modifiez-le.', [], 422);
        }

        $rate = VtcFlatRate::create($data);
        AuditLogger::log('vtc.flat_rate.created', 'Forfait '.$rate->load(['origin', 'destination'])->label()." : {$rate->price} €", $rate, newValues: $data, tags: ['vtc', 'pricing']);

        return $this->index();
    }

    /**
     * @tags Admin - VTC Forfaits
     *
     * @authenticated
     */
    public function updateFlatRate(Request $request, string $uuid): JsonResponse
    {
        $rate = VtcFlatRate::where('uuid', $uuid)->firstOrFail();
        $data = $this->flatRateData($request, $rate);
        $old = $rate->only(array_keys($data));
        $rate->update($data);
        AuditLogger::log('vtc.flat_rate.updated', 'Forfait '.$rate->load(['origin', 'destination'])->label(), $rate, $old, $data, tags: ['vtc', 'pricing']);

        return $this->index();
    }

    /**
     * @tags Admin - VTC Forfaits
     *
     * @authenticated
     */
    public function destroyFlatRate(string $uuid): JsonResponse
    {
        $rate = VtcFlatRate::with(['origin', 'destination'])->where('uuid', $uuid)->firstOrFail();
        AuditLogger::log('vtc.flat_rate.deleted', 'Suppression du forfait '.$rate->label(), $rate, $rate->toArray(), tags: ['vtc', 'pricing']);
        $rate->delete();

        return $this->index();
    }

    // ------------------------------------------------------- Globe %

    /**
     * @tags Admin - VTC Forfaits
     *
     * @authenticated
     */
    public function storeAdjustment(Request $request): JsonResponse
    {
        $rule = VtcPriceAdjustment::create($this->adjustmentData($request));
        AuditLogger::log('vtc.adjustment.created', "Règle horaire {$rule->name} ({$rule->percent} %)", $rule, tags: ['vtc', 'pricing']);

        return $this->index();
    }

    /**
     * @tags Admin - VTC Forfaits
     *
     * @authenticated
     */
    public function updateAdjustment(Request $request, string $uuid): JsonResponse
    {
        $rule = VtcPriceAdjustment::where('uuid', $uuid)->firstOrFail();
        $rule->update($this->adjustmentData($request, partial: true));
        AuditLogger::log('vtc.adjustment.updated', "Règle horaire {$rule->name} ({$rule->percent} %)", $rule, tags: ['vtc', 'pricing']);

        return $this->index();
    }

    /**
     * @tags Admin - VTC Forfaits
     *
     * @authenticated
     */
    public function destroyAdjustment(string $uuid): JsonResponse
    {
        VtcPriceAdjustment::where('uuid', $uuid)->firstOrFail()->delete();

        return $this->index();
    }

    // ---------------------------------------------------------- Tester

    /**
     * Price a trip between two addresses as a client would see it: zones
     * found, forfait applied (or not), price per category.
     *
     * @tags Admin - VTC Forfaits
     *
     * @authenticated
     */
    public function test(Request $request, VtcFlatRateService $flatRates, VtcPricingService $pricing, LocationService $location): JsonResponse
    {
        $request->validate([
            'from.address' => 'required|string', 'from.latitude' => 'required|numeric', 'from.longitude' => 'required|numeric',
            'to.address' => 'required|string', 'to.latitude' => 'required|numeric', 'to.longitude' => 'required|numeric',
            'scheduled_at' => 'nullable|date',
        ]);

        $from = ['latitude' => (float) $request->input('from.latitude'), 'longitude' => (float) $request->input('from.longitude'), 'address' => $request->input('from.address')];
        $to = ['latitude' => (float) $request->input('to.latitude'), 'longitude' => (float) $request->input('to.longitude'), 'address' => $request->input('to.address')];
        $route = $location->routeDistance($from['latitude'], $from['longitude'], $to['latitude'], $to['longitude']);

        $prices = $pricing->priceAllCategories([
            'distance_km' => (float) $route['distance_km'],
            'duration_minutes' => (int) $route['duration_minutes'],
            'legs' => 1,
            'is_round_trip' => false,
            'passengers' => 1,
            'luggage' => 0,
            'pickup' => $from,
            'dropoff' => $to,
            'stops' => [],
            'scheduled_at' => $request->input('scheduled_at') ?? now(),
        ]);

        return $this->sendResponse([
            'from' => ['postal_code' => $location->postalCodeAt($from['latitude'], $from['longitude'], $from['address'])['postal_code'], 'zones' => $flatRates->zonesAt($from)->pluck('name')],
            'to' => ['postal_code' => $location->postalCodeAt($to['latitude'], $to['longitude'], $to['address'])['postal_code'], 'zones' => $flatRates->zonesAt($to)->pluck('name')],
            'distance_km' => (float) $route['distance_km'],
            'duration_minutes' => (int) $route['duration_minutes'],
            'prices' => collect($prices)->map(fn ($p) => [
                'category' => $p['category_name'],
                'mode' => $p['pricing_mode'],
                'flat_rate' => $p['flat_rate']['label'] ?? null,
                'time_adjustment' => $p['time_adjustment'],
                'final_total' => $p['final_total'],
            ]),
        ], 'Test de tarif.');
    }

    // ---------------------------------------------------------- Helpers

    private function zoneData(Request $request, ?VtcZone $zone = null): array
    {
        $data = $request->validate([
            'name' => [$zone ? 'sometimes' : 'required', 'string', 'max:150'],
            'country_code' => ['sometimes', 'string', 'size:2'],
            'kind' => [$zone ? 'sometimes' : 'required', 'in:postal_codes,radius'],
            'postal_codes' => ['required_if:kind,postal_codes', 'nullable', 'array', 'max:500'],
            'postal_codes.*' => ['string', 'regex:/^[A-Za-z0-9 \-]{2,10}$/'],
            'address' => ['nullable', 'string', 'max:500'],
            'center_latitude' => ['required_if:kind,radius', 'nullable', 'numeric', 'between:-90,90'],
            'center_longitude' => ['required_if:kind,radius', 'nullable', 'numeric', 'between:-180,180'],
            'radius_km' => ['required_if:kind,radius', 'nullable', 'numeric', 'min:0.1', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
        ], ['postal_codes.*.regex' => 'Code postal invalide : :input.']);

        if (isset($data['postal_codes'])) {
            $data['postal_codes'] = array_values(array_unique(array_map([VtcZone::class, 'normalize'], $data['postal_codes'])));
        }
        if (isset($data['country_code'])) {
            $data['country_code'] = strtoupper($data['country_code']);
        }

        return $data;
    }

    private function flatRateData(Request $request, ?VtcFlatRate $rate = null): array
    {
        $required = $rate ? 'sometimes' : 'required';
        $data = $request->validate([
            'origin_zone_id' => [$required, 'string', 'exists:vtc_zones,uuid'],
            'destination_zone_id' => [$required, 'string', 'exists:vtc_zones,uuid', 'different:origin_zone_id'],
            'price' => [$required, 'numeric', 'min:0', 'max:100000'],
            'bidirectional' => ['sometimes', 'boolean'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'category_prices' => ['sometimes', 'nullable', 'array'],
            'category_prices.*' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'is_active' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:255'],
        ], ['destination_zone_id.different' => 'Le départ et l\'arrivée doivent être deux zones différentes.']);

        foreach (['origin_zone_id', 'destination_zone_id'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = VtcZone::where('uuid', $data[$key])->value('id');
            }
        }
        if (isset($data['category_prices'])) {
            $data['category_prices'] = array_filter($data['category_prices'], fn ($v) => $v !== null && $v !== '');
        }

        $price = (float) ($data['price'] ?? $rate?->price ?? 0);
        if (($data['is_active'] ?? $rate?->is_active ?? true) && $price <= 0) {
            throw \Illuminate\Validation\ValidationException::withMessages(['price' => 'Saisissez un prix avant d\'activer ce forfait.']);
        }

        return $data;
    }

    private function adjustmentData(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$required, 'string', 'max:150'],
            'percent' => [$required, 'numeric', 'between:-90,200', 'not_in:0'],
            'days' => [$required, 'array', 'min:1'],
            'days.*' => ['integer', 'between:1,7'],
            'start_time' => [$required, 'date_format:H:i'],
            'end_time' => [$required, 'date_format:H:i'],
            'applies_to' => ['sometimes', Rule::in(['all', 'flat_rate', 'meter'])],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    private function zone(VtcZone $z): array
    {
        return [
            'id' => $z->uuid, 'name' => $z->name, 'country_code' => $z->country_code, 'kind' => $z->kind,
            'postal_codes' => $z->postal_codes ?? [], 'address' => $z->address,
            'center_latitude' => $z->center_latitude !== null ? (float) $z->center_latitude : null,
            'center_longitude' => $z->center_longitude !== null ? (float) $z->center_longitude : null,
            'radius_km' => $z->radius_km !== null ? (float) $z->radius_km : null,
            'is_active' => $z->is_active, 'sort_order' => $z->sort_order,
        ];
    }

    private function flatRate(VtcFlatRate $r): array
    {
        return [
            'id' => $r->uuid,
            'origin' => ['id' => $r->origin?->uuid, 'name' => $r->origin?->name],
            'destination' => ['id' => $r->destination?->uuid, 'name' => $r->destination?->name],
            'bidirectional' => $r->bidirectional,
            'price' => (float) $r->price,
            'currency' => $r->currency,
            'category_prices' => $r->category_prices ?? (object) [],
            'is_active' => $r->is_active,
            'notes' => $r->notes,
        ];
    }

    private function adjustment(VtcPriceAdjustment $a): array
    {
        return [
            'id' => $a->uuid, 'name' => $a->name, 'percent' => (float) $a->percent, 'days' => $a->days ?? [],
            'start_time' => substr((string) $a->start_time, 0, 5), 'end_time' => substr((string) $a->end_time, 0, 5),
            'applies_to' => $a->applies_to, 'is_active' => $a->is_active,
        ];
    }
}
