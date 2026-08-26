@extends('emails.layout')

@section('title', 'Votre simulation de course')

@section('content')
<div class="greeting">
    Bonjour{{ $quote->user ? ' '.$quote->user->first_name : '' }},
</div>

<p>
    Voici le récapitulatif de votre simulation de course sur <strong>LCP VTC</strong>.
    Cette estimation est valable jusqu'au {{ $quote->expires_at->format('d/m/Y à H:i') }}.
</p>

<div class="info-box">
    <h3 style="margin-top: 0; color: #667eea;">📍 Détails du trajet</h3>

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
        <span class="info-value">{{ $quote->estimated_duration_min }} min</span>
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

<div class="info-box" style="border-left-color: #28a745;">
    <h3 style="margin-top: 0; color: #28a745;">💶 Prix estimé</h3>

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
        <span class="info-value"><strong style="font-size: 20px; color: #667eea;">{{ number_format($pricing['final_total'], 2) }} €</strong></span>
    </div>
</div>

<div class="text-center mt-20">
    <a href="{{ config('app.frontend_url') }}/simuler" class="button">
        Finaliser ma réservation
    </a>
</div>

<div class="divider"></div>

<p class="text-muted">
    Cette simulation ne constitue pas une réservation. Pour confirmer votre course, finalisez votre paiement
    depuis la page de simulation avant son expiration.
</p>
@endsection
