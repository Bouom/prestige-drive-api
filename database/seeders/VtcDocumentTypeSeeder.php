<?php

namespace Database\Seeders;

use App\Models\DocumentType;
use Illuminate\Database\Seeder;

/**
 * Document types of the VTC module (vtc_spec.md §5.2, §5.4). Additive: the
 * 12 LCP types are untouched. A VTC driver reuses the LCP driving_license,
 * id_card and vtc_card types, so a document already sent for LCP counts here.
 *
 * Which types each provider needs is decided by VtcComplianceService.
 */
class VtcDocumentTypeSeeder extends Seeder
{
    public function run(): void
    {
        $pdfOrImage = ['pdf', 'jpg', 'jpeg', 'png'];
        $image = ['jpg', 'jpeg', 'png'];

        $types = [
            // Statut — independent and company
            ['vtc_kbis', 'Extrait KBIS (ou relevé SIRENE) de moins de 3 mois', ['vtc_provider'], true, false, true],
            ['vtc_address_proof', 'Justificatif d\'adresse de moins de 3 mois', ['vtc_provider'], true, false, false],
            ['vtc_rc_pro', 'Assurance de l\'entreprise (RC exploitation)', ['vtc_provider'], true, true, true],
            ['vtc_tax_settings', 'Paramètres des taxes / informations fiscales', ['vtc_provider'], true, false, false],

            // Driver — independent and company drivers (with the LCP types above)
            ['vtc_registry_certificate', 'Certificat d\'inscription au registre VTC', ['vtc_driver'], true, true, true],
            ['vtc_rir', 'Relevé d\'Information Restreint (RIR)', ['vtc_driver'], true, false, false],
            ['vtc_profile_photo', 'Photo de profil', ['vtc_driver'], true, false, false, $image],
            ['vtc_card_visit_certificate', 'Certificat de visite pour carte VTC', ['vtc_driver'], false, true, false],
            ['vtc_license_visit_certificate', 'Certificat de visite médicale (permis de conduire)', ['vtc_driver'], false, true, false],

            // Gérant / associés — company
            ['vtc_associate_id', 'Pièce d\'identité (CNI / passeport)', ['vtc_associate'], true, true, true],
            ['vtc_associate_address_proof', 'Justificatif d\'adresse de moins de 3 mois', ['vtc_associate'], true, false, false],

            // Vehicle
            ['vtc_vehicle_rc_insurance', 'Assurance du véhicule (RC circulation)', ['vtc_vehicle'], true, true, true],
            ['vtc_vehicle_paid_transport_insurance', 'Attestation d\'assurance à titre onéreux', ['vtc_vehicle'], true, true, false],
            ['vtc_vehicle_registration', 'Carte grise', ['vtc_vehicle'], true, false, true],
            ['vtc_macaron', 'Macaron VTC', ['vtc_vehicle'], false, false, false],
            ['vtc_photo_front', 'Photo avant (plaque visible)', ['vtc_vehicle'], true, false, false, $image],
            ['vtc_photo_rear', 'Photo arrière (plaque visible)', ['vtc_vehicle'], true, false, false, $image],
            ['vtc_photo_left', 'Photo côté gauche', ['vtc_vehicle'], true, false, false, $image],
            ['vtc_photo_right', 'Photo côté droit', ['vtc_vehicle'], true, false, false, $image],
            ['vtc_photo_roof', 'Photo du toit', ['vtc_vehicle'], true, false, false, $image],
        ];

        foreach ($types as $index => $row) {
            [$name, $label, $appliesTo, $required, $expiry, $number] = $row;

            DocumentType::updateOrCreate(['name' => $name], [
                'display_name' => $label,
                'applies_to' => $appliesTo,
                'is_required' => $required,
                'requires_expiry_date' => $expiry,
                'requires_document_number' => $number,
                'allowed_file_types' => $row[6] ?? $pdfOrImage,
                'max_file_size_mb' => 10,
                'requires_admin_approval' => true,
                'expiry_alert_days_before' => 60,
                'is_active' => true,
                'sort_order' => 100 + $index,
            ]);
        }

        $this->command?->info('VTC document types seeded.');
    }
}
