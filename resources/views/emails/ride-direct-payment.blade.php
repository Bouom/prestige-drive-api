@extends('emails.layout')

@section('title', 'Paiement à percevoir')

@section('content')
    <div class="greeting">
        Bonjour {{ $driver?->first_name }},
    </div>

    <p>
        Le client réglera cette course <strong>{{ $channelLabel }}</strong>, directement entre vos mains.
        Pensez à déclarer l'encaissement dans l'application une fois la course terminée.
    </p>

    <div class="info-box">
        <h3 style="margin-top: 0; color: #667eea;">💶 Paiement {{ $channelLabel }}</h3>

        <div class="info-row">
            <span class="info-label">N° de course :</span>
            <span class="info-value"><strong>{{ $ride->booking_reference ?? $ride->uuid }}</strong></span>
        </div>

        <div class="info-row">
            <span class="info-label">Date et heure :</span>
            <span class="info-value">{{ $ride->scheduled_at ? $ride->scheduled_at->format('d/m/Y à H:i') : 'À confirmer' }}</span>
        </div>

        <div class="divider"></div>

        <div class="info-row">
            <span class="info-label">👤 Passager :</span>
            <span class="info-value">{{ $passenger->first_name }} {{ $passenger->last_name }}</span>
        </div>

        <div class="info-row">
            <span class="info-label">🔵 Prise en charge :</span>
        </div>
        <div class="info-row" style="margin-left: 20px;">
            <span class="info-value">{{ $ride->pickup_address }}</span>
        </div>

        <div class="info-row">
            <span class="info-label">🔴 Destination :</span>
        </div>
        <div class="info-row" style="margin-left: 20px;">
            <span class="info-value">{{ $ride->dropoff_address }}</span>
        </div>

        <div class="divider"></div>

        <div class="info-row">
            <span class="info-label">💰 Montant à percevoir :</span>
            <span class="info-value"><strong>{{ number_format($ride->final_price, 2) }} €</strong></span>
        </div>
    </div>

    <div class="text-center mt-20">
        <a href="{{ config('app.frontend_url') }}/driver/rides/{{ $ride->uuid }}" class="button">
            Déclarer l'encaissement
        </a>
    </div>

    <p class="text-muted" style="margin-top: 20px;">
        <strong>Important :</strong>
    </p>
    <ul class="text-muted">
        <li>Le montant perçu est enregistré sur votre compte LCP</li>
        <li>La part revenant à LCP sera déduite de votre solde</li>
        <li>Déclarez l'encaissement dès la fin de la course</li>
    </ul>
@endsection
