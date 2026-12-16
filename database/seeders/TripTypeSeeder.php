<?php

namespace Database\Seeders;

use App\Models\TripType;
use Illuminate\Database\Seeder;

class TripTypeSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $tripTypes = [
            [
                'name' => 'personal',
                'display_name' => 'Personnel',
                'description' => 'Transport pour particuliers',
                'is_active' => true,
                'sort_order' => 1,
            ],
            [
                'name' => 'professional',
                'display_name' => 'Professionnel',
                'description' => 'Transport réservé aux sociétés et aux professionnels',
                'is_active' => true,
                'sort_order' => 2,
            ],
            [
                'name' => 'event',
                'display_name' => 'Événementiel',
                'description' => 'Transport pour événements spéciaux (mariages, soirées, etc.)',
                'is_active' => true,
                'sort_order' => 3,
            ],
            // [
            //     'name' => 'transfer',
            //     'display_name' => 'Transfert Simple',
            //     'description' => 'Transfert standard de point A au point B',
            //     'is_active' => true,
            //     'sort_order' => 4,
            // ],
            // [
            //     'name' => 'round_trip',
            //     'display_name' => 'Aller-Retour',
            //     'description' => 'Trajet aller-retour avec retour au point de départ',
            //     'is_active' => true,
            //     'sort_order' => 5,
            // ],
            // [
            //     'name' => 'hourly',
            //     'display_name' => 'Mise à disposition',
            //     'description' => 'Mise à disposition du chauffeur pour une durée déterminée',
            //     'is_active' => true,
            //     'sort_order' => 6,
            // ],
        ];

        foreach ($tripTypes as $type) {
            TripType::updateOrCreate(
                ['name' => $type['name']],
                $type
            );
        }

        $this->command->info('Trip types seeded successfully.');
    }
}
