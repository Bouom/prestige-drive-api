<?php

namespace Database\Seeders;

use App\Models\VehicleBrand;
use App\Models\VtcBrandSupplement;
use App\Models\VtcCategory;
use App\Models\VtcPricingRule;
use Illuminate\Database\Seeder;

/**
 * VTC reference data. Idempotent: categories are matched on code, and an
 * existing pricing rule or supplement is never overwritten — once an admin
 * has set a price, re-seeding must not reset it.
 *
 * Pricing follows the owner's decisions (vtc_spec.md §7.1): the per-km rate is
 * left null so it follows the active LCP Prix rate, and each category only
 * carries its multiplier.
 */
class VtcSeeder extends Seeder
{
    private const CATEGORIES = [
        [
            'code' => 'eco',
            'name' => 'Eco',
            'description' => 'Véhicule économique et confortable.',
            'max_passengers' => 4,
            'max_luggage' => 3,
            'allows_mise_a_disposition' => false,
            'is_popular' => false,
            'is_electric_only' => false,
            'multiplier' => 1.00,
        ],
        [
            'code' => 'electrique',
            'name' => '100 % Électrique',
            'description' => 'Véhicule 100 % électrique (Tesla, BYD…).',
            'max_passengers' => 4,
            'max_luggage' => 3,
            'allows_mise_a_disposition' => false,
            'is_popular' => false,
            'is_electric_only' => true,
            'multiplier' => 1.10,
        ],
        [
            'code' => 'berline',
            'name' => 'Berline',
            'description' => 'Berline confortable, véhicules hybrides bas carbone.',
            'max_passengers' => 4,
            'max_luggage' => 3,
            'allows_mise_a_disposition' => true,
            'is_popular' => true,
            'is_electric_only' => false,
            'multiplier' => 1.15,
        ],
        [
            'code' => 'berline_affaires',
            'name' => 'Berline affaires',
            'description' => 'Véhicule haut de gamme (Mercedes, Audi, BMW…).',
            'max_passengers' => 4,
            'max_luggage' => 3,
            'allows_mise_a_disposition' => true,
            'is_popular' => false,
            'is_electric_only' => false,
            'multiplier' => 1.40,
        ],
        [
            'code' => 'van',
            'name' => 'Van',
            'description' => 'Idéal pour les voyages en famille ou entre amis.',
            'max_passengers' => 6,
            'max_luggage' => 7,
            'allows_mise_a_disposition' => true,
            'is_popular' => false,
            'is_electric_only' => false,
            'multiplier' => 1.50,
        ],
        [
            'code' => 'prestige',
            'name' => 'Prestige',
            'description' => 'Classe S et équivalents — le plus haut niveau de confort.',
            'max_passengers' => 3,
            'max_luggage' => 3,
            'allows_mise_a_disposition' => true,
            'is_popular' => false,
            'is_electric_only' => false,
            'multiplier' => 1.80,
        ],
    ];

    /** Brands offered as a paid choice (vtc_spec.md §4.4). */
    private const BRANDS = ['Mercedes-Benz', 'BMW', 'Audi', 'Tesla'];

    public function run(): void
    {
        $this->call([VtcDocumentTypeSeeder::class, VtcFlatRateSeeder::class]);

        $brandIds = VehicleBrand::whereIn('name', self::BRANDS)->pluck('id');

        foreach (self::CATEGORIES as $index => $data) {
            $multiplier = $data['multiplier'];
            unset($data['multiplier']);

            $category = VtcCategory::updateOrCreate(
                ['code' => $data['code']],
                array_merge($data, ['allows_brand_choice' => true, 'is_active' => true, 'sort_order' => $index + 1])
            );

            VtcPricingRule::firstOrCreate(
                ['vtc_category_id' => $category->id],
                ['multiplier' => $multiplier, 'base_fee' => 0]
            );

            // Supplements start inactive at 0 €: the amount is the owner's call,
            // and a brand must not be offered for free by accident.
            foreach ($brandIds as $brandId) {
                VtcBrandSupplement::firstOrCreate(
                    ['vtc_category_id' => $category->id, 'vehicle_brand_id' => $brandId],
                    ['amount' => 0, 'is_active' => false]
                );
            }
        }

        $this->command?->info('VTC categories, pricing and brand supplements seeded.');
    }
}
