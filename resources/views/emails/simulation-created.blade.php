@extends('emails.layout')

@section('title', 'Votre simulation de course - location de chauffeur sans vehicule')

@section('content')
<div class="greeting">
    Bonjour{{ $quote->user ? ' '.$quote->user->first_name : '' }},
</div>

<p>
    Voici le récapitulatif de votre simulation de course sur <strong>Louer un Chauffeur Prestige</strong>.
    Cette estimation est valable jusqu'au {{ $quote->expires_at->format('d/m/Y à H:i') }}.
</p>

<div class="info-box">
    <h3 style="margin-top: 0; color: #DC2626;">📍 Détails du trajet</h3>

    <div class="info-row">
        <span class="info-label">🔵 Départ :</span>
        <span class="info-value">{{ $quote->pickup_address }}</span>
    </div>

    <div class="info-row">
        <span class="info-label">🔴 Arrivée :</span>
        <span class="info-value">{{ $quote->dropoff_address }}</span>
    </div>

    <div class="divider"></div>

    <div class="info-row">
        <span class="info-label">Type de trajet :</span>
        <span class="info-value">{{ $quote->tripType->display_name ?? 'Standard' }}</span>
    </div>

    @if($quote->is_round_trip)
    <div class="info-row">
        <span class="info-label">Aller-retour :</span>
        <span class="info-value">Oui</span>
    </div>
    @endif

    <div class="info-row">
        <span class="info-label">Date souhaitée :</span>
        <span class="info-value">{{ $quote->scheduled_at ? $quote->scheduled_at->format('d/m/Y à H:i') : 'Immédiatement' }}</span>
    </div>

    <div class="info-row">
        <span class="info-label">Distance estimée :</span>
        <span class="info-value">{{ number_format($quote->estimated_distance_km, 1) }} km</span>
    </div>

    <div class="info-row">
        <span class="info-label">Durée estimée :</span>
        <span class="info-value">{{ \App\Models\Ride::formatDuration($quote->estimated_duration_min) }}</span>
    </div>

    @if($quote->vehicleBrand || $quote->vehicleModel)
    <div class="info-row">
        <span class="info-label">Véhicule :</span>
        <span class="info-value">{{ $quote->vehicleBrand->name ?? '' }} {{ $quote->vehicleModel->name ?? '' }}</span>
    </div>
    @endif

    <div class="info-row">
        <span class="info-label">Passagers :</span>
        <span class="info-value">{{ $quote->passenger_count }}</span>
    </div>
</div>

<div class="info-box" style="border-left-color: #DC2626; background-color: #fef2f2;">
    <h3 style="margin-top: 0; color: #DC2626;">💶 Prix estimé</h3>

    <div class="info-row">
        <span class="info-label">Prix hors taxe (H.T.) :</span>
        <span class="info-value">{{ number_format($pricing['subtotal'] - ($pricing['total_discounts'] ?? 0), 2) }} €</span>
    </div>

    <div class="info-row">
        <span class="info-label">TVA 20% :</span>
        <span class="info-value">{{ number_format($pricing['tax_amount'], 2) }} €</span>
    </div>

    <div class="divider"></div>

    <div class="info-row">
        <span class="info-label">Net à payer TTC :</span>
        <span class="info-value"><strong style="font-size: 20px; color: #DC2626;">{{ number_format($pricing['final_total'], 2) }} €</strong></span>
    </div>
</div>

<div style="background-color: #f9fafb; border: 1px solid #e5e7eb; border-radius: 8px; padding: 20px; margin: 25px 0;">
    <h3 style="margin-top: 0; color: #111827; font-size: 16px; text-align: center;">
        💳 Choisissez votre mode de paiement pour valider la réservation
    </h3>
    <p style="text-align: center; color: #4b5563; font-size: 13px; margin-bottom: 20px;">
        Un chauffeur ne pourra être assigné à votre course qu'après validation de l'une de ces 3 options :
    </p>

    <!-- Option 1: Payer la totalité -->
    <div style="background: #ffffff; border: 2px solid #DC2626; border-radius: 8px; padding: 15px; margin-bottom: 12px;">
        <table style="width: 100%; border-collapse: collapse; margin-bottom: 8px;">
            <tr>
                <td style="vertical-align: middle;">
                    <strong style="color: #DC2626; font-size: 15px;">Option 1 : Payer maintenant (100%)</strong>
                </td>
                <td style="text-align: right; vertical-align: middle;">
                    <span style="background: #fee2e2; color: #991b1b; padding: 4px 10px; border-radius: 4px; font-weight: bold; font-size: 14px;">
                        {{ number_format($pricing['final_total'], 2) }} €
                    </span>
                </td>
            </tr>
        </table>
        <p style="color: #64748b; font-size: 12px; margin: 0 0 12px 0;">
            Réglez la totalité par carte bancaire (Visa / Mastercard) dès maintenant pour sécuriser immédiatement votre course.
        </p>
        <div style="text-align: center;">
            <a href="{{ config('app.frontend_url') }}/reservation/finaliser?quote={{ $quote->id }}&mode=full" style="display: inline-block; padding: 10px 24px; background: #DC2626; color: #ffffff; text-decoration: none; border-radius: 5px; font-weight: 600; font-size: 13px;">
                Payer la totalité ({{ number_format($pricing['final_total'], 2) }} €)
            </a>
        </div>
    </div>

    <!-- Option 2: Réserver avec acompte 1/3 -->
    <div style="background: #ffffff; border: 2px solid #b91c1c; border-radius: 8px; padding: 15px; margin-bottom: 12px;">
        <table style="width: 100%; border-collapse: collapse; margin-bottom: 8px;">
            <tr>
                <td style="vertical-align: middle;">
                    <strong style="color: #b91c1c; font-size: 15px;">Option 2 : Réserver (Acompte d'un tiers)</strong>
                </td>
                <td style="text-align: right; vertical-align: middle;">
                    <span style="background: #fef2f2; color: #991b1b; padding: 4px 10px; border-radius: 4px; font-weight: bold; font-size: 14px;">
                        {{ number_format($pricing['final_total'] / 3, 2) }} €
                    </span>
                </td>
            </tr>
        </table>
        <p style="color: #64748b; font-size: 12px; margin: 0 0 12px 0;">
            Bloquez votre chauffeur en versant un acompte de 33% par carte. Le solde restant ({{ number_format($pricing['final_total'] - ($pricing['final_total'] / 3), 2) }} €) sera réglé ultérieurement.
        </p>
        <div style="text-align: center;">
            <a href="{{ config('app.frontend_url') }}/reservation/finaliser?quote={{ $quote->id }}&mode=advance" style="display: inline-block; padding: 10px 24px; background: #b91c1c; color: #ffffff; text-decoration: none; border-radius: 5px; font-weight: 600; font-size: 13px;">
                Réserver avec acompte ({{ number_format($pricing['final_total'] / 3, 2) }} €)
            </a>
        </div>
    </div>

    <!-- Option 3: Payer plus tard en cash -->
    <div style="background: #ffffff; border: 2px solid #4b5563; border-radius: 8px; padding: 15px;">
        <table style="width: 100%; border-collapse: collapse; margin-bottom: 8px;">
            <tr>
                <td style="vertical-align: middle;">
                    <strong style="color: #374151; font-size: 15px;">Option 3 : Payer en espèces au chauffeur</strong>
                </td>
                <td style="text-align: right; vertical-align: middle;">
                    <span style="background: #f3f4f6; color: #1f2937; padding: 4px 10px; border-radius: 4px; font-weight: bold; font-size: 14px;">
                        0,00 € immédiat
                    </span>
                </td>
            </tr>
        </table>
        <p style="color: #64748b; font-size: 12px; margin: 0 0 12px 0;">
            Réglez directement {{ number_format($pricing['final_total'], 2) }} € en espèces au chauffeur à bord. Une empreinte de carte bancaire (aucun débit) valide votre réservation.
        </p>
        <div style="text-align: center;">
            <a href="{{ config('app.frontend_url') }}/reservation/finaliser?quote={{ $quote->id }}&mode=cash_setup" style="display: inline-block; padding: 10px 24px; background: #374151; color: #ffffff; text-decoration: none; border-radius: 5px; font-weight: 600; font-size: 13px;">
                Valider le paiement en espèces (0 € débité)
            </a>
        </div>
    </div>
</div>

<div class="divider"></div>

<p class="text-muted">
    <strong>Validité du devis :</strong> Cette estimation est valable jusqu'au {{ $quote->expires_at ? $quote->expires_at->format('d/m/Y à H:i') : '' }}.
    Dès confirmation de l'un des 3 modes de règlement ci-dessus, votre course sera planifiée et un chauffeur qualifié vous sera automatiquement assigné.
</p>
@endsection
