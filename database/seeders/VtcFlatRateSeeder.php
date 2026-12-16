<?php

namespace Database\Seeders;

use App\Models\VtcFlatRate;
use App\Models\VtcZone;
use Illuminate\Database\Seeder;

/**
 * Forfait zones agreed with the owner: Paris split into rive gauche and rive
 * droite, and the four airports. Prices are the owner's to set in the admin,
 * so every forfait starts at 0 € and inactive. Idempotent and never
 * overwrites a zone or price an admin has already changed.
 */
class VtcFlatRateSeeder extends Seeder
{
    private const PARIS_ZONES = [
        'Paris rive gauche' => ['75005', '75006', '75007', '75013', '75014', '75015'],
        // 75116 is the second postal code of the 16e.
        'Paris rive droite' => ['75001', '75002', '75003', '75004', '75008', '75009', '75010', '75011', '75012',
            '75016', '75116', '75017', '75018', '75019', '75020'],
    ];

    /** name => [address, latitude, longitude, radius km] */
    private const AIRPORTS = [
        'Aéroport Roissy CDG' => ['Aéroport Paris-Charles de Gaulle, 95700 Roissy-en-France', 49.0097, 2.5479, 4.0],
        'Aéroport Orly' => ['Aéroport Paris-Orly, 94390 Orly', 48.7262, 2.3652, 3.0],
        'Aéroport Le Bourget' => ['Aéroport Paris-Le Bourget, 93350 Le Bourget', 48.9694, 2.4414, 2.0],
        'Aéroport Beauvais-Tillé' => ['Aéroport Beauvais-Tillé, 60000 Tillé', 49.4544, 2.1128, 2.0],
    ];

    public function run(): void
    {
        $order = 1;
        $paris = [];
        foreach (self::PARIS_ZONES as $name => $codes) {
            $paris[] = VtcZone::firstOrCreate(['name' => $name], [
                'country_code' => 'FR', 'kind' => 'postal_codes', 'postal_codes' => $codes, 'sort_order' => $order++,
            ]);
        }

        $airports = [];
        foreach (self::AIRPORTS as $name => [$address, $lat, $lng, $radius]) {
            $airports[] = VtcZone::firstOrCreate(['name' => $name], [
                'country_code' => 'FR', 'kind' => 'radius', 'address' => $address,
                'center_latitude' => $lat, 'center_longitude' => $lng, 'radius_km' => $radius, 'sort_order' => $order++,
            ]);
        }

        foreach ($paris as $origin) {
            foreach ($airports as $destination) {
                VtcFlatRate::firstOrCreate(
                    ['origin_zone_id' => $origin->id, 'destination_zone_id' => $destination->id],
                    ['price' => 0, 'currency' => 'EUR', 'bidirectional' => true, 'is_active' => false]
                );
            }
        }

        $this->command?->info('VTC forfait zones seeded (prices to set in the admin).');
    }
}
