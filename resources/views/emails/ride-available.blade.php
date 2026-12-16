@extends('emails.layout')

@section('title', 'Nouvelle course disponible')

@section('content')
<div class="greeting">
    Bonjour {{ $driver->first_name }},
</div>

<p>
    @if($customMessage)
        {{ $customMessage }}
    @else
        Une nouvelle course confirmée est désormais disponible sur la plateforme.
    @endif
</p>

<div class="info-box">
    <h3 style="margin-top: 0; color: #DC2626;">🚗 Course disponible</h3>

    <div class="info-row">
        <span class="info-label">Réf. course :</span>
        <span class="info-value"><strong>{{ $ride->booking_reference ?? $ride->uuid }}</strong></span>
    </div>

    <div class="info-row">
        <span class="info-label">Date et heure de départ :</span>
        <span class="info-value"><strong>{{ $ride->scheduled_at ? $ride->scheduled_at->format('d/m/Y à H:i') : 'Immédiatement' }}</strong></span>
    </div>

    <div class="divider"></div>

    <div class="info-row">
        <span class="info-label">🔵 Lieu de prise en charge :</span>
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
        <span class="info-label">Distance estimée :</span>
        <span class="info-value">{{ number_format($ride->estimated_distance_km, 1) }} km</span>
    </div>

    <div class="info-row">
        <span class="info-label">Durée estimée :</span>
        <span class="info-value">{{ $ride->formatted_estimated_duration }}</span>
    </div>
</div>

<p style="text-align: center; margin: 30px 0;">
    <a href="{{ config('app.frontend_url', 'http://localhost:8080') }}/mon-compte/courses-disponibles" class="button" style="background-color: #0f172a; color: #ffffff; padding: 12px 24px; text-decoration: none; border-radius: 6px; font-weight: bold; display: inline-block;">
        Prendre la course sur votre espace
    </a>
</p>

<p style="font-size: 13px; color: #64748b; text-align: center;">
    <em>Rappel : Les courses disponibles sont attribuées au premier chauffeur qui les accepte. Les détails complets du client et du véhicule seront débloqués dès la prise en charge.</em>
</p>
@endsection
