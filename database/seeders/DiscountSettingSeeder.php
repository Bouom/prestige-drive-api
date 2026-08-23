<?php

namespace Database\Seeders;

use App\Models\AppSetting;
use Illuminate\Database\Seeder;

/**
 * The all-clients discount. Per-client discounts live on the user record
 * and personalised codes on `promo_codes.user_id`; this is the third
 * source PricingService weighs.
 */
class DiscountSettingSeeder extends Seeder
{
    public function run(): void
    {
        AppSetting::updateOrCreate(
            ['key' => 'global_discount_percentage'],
            [
                'type' => 'float',
                'description' => 'Remise appliquée à tous les clients, en pourcentage. 0 pour désactiver.',
                'group_name' => 'pricing',
                'is_public' => false,
            ]
        );

        // Only set the value on first creation, so re-seeding never wipes
        // a discount the admin configured.
        $setting = AppSetting::where('key', 'global_discount_percentage')->first();

        if ($setting->value === null) {
            $setting->update(['value' => '0']);
        }
    }
}
