@extends('emails.layout')

@section('title', 'Course VTC')

@section('content')
@php
    $customer = $ride->customer;
    $driverUser = $ride->driver?->user;
    $vehicle = $ride->vehicle;
    $greetingName = $recipient === 'driver' ? $driverUser?->first_name : $customer?->first_name;
@endphp

<div class="greeting">
    Bonjour {{ $greetingName }},
</div>

@switch($kind)
    @case('booking_confirmed')
        <p>
            Votre réservation est prise en compte. Nous vous remercions de votre confiance.
        </p>
        <p>
            <strong>Vous recevrez les coordonnées de votre chauffeur {{ $detailsHours }} heures avant la prise en charge</strong>
            (ou dès son affectation si la course est plus proche). Il prendra contact avec vous pour la prise en charge.
        </p>
        @break

    @case('driver_details')
        <p>Voici les coordonnées du chauffeur qui assurera votre course :</p>
        @break

    @case('client_details')
        <p>Voici les coordonnées complètes du client pour la course qui vous est attribuée :</p>
        @break

    @case('assignment')
        <p>
            La course ci-dessous vous est attribuée. Les coordonnées complètes du client vous seront envoyées
            {{ $detailsHours }} heures avant la prise en charge.
        </p>
        @break

    @case('reminder')
        <p>
            Petit rappel : votre course VTC a lieu le
            <strong>{{ $ride->scheduled_at->format('d/m/Y à H:i') }}</strong>.
        </p>
        @break

    @case('cancelled')
        <p>Votre course VTC a été annulée.</p>
        @if($ride->cancellation_reason)
            <p><strong>Motif :</strong> {{ $ride->cancellation_reason }}</p>
        @endif
        @if((float) $ride->amount_paid > 0)
            <p>Le remboursement éventuel vous sera confirmé par e-mail.</p>
        @endif
        @break
@endswitch

<div class="info-box">
    <h3 style="margin-top: 0; color: #DC2626;">Course {{ $ride->booking_reference }}</h3>

    <div class="info-row">
        <span class="info-label">Date et heure :</span>
        <span class="info-value">
            {{ $ride->ride_type === 'immediate' ? 'Immédiate — ' : '' }}{{ $ride->scheduled_at->format('d/m/Y à H:i') }}
            @if($ride->requires_date_confirmation) (à confirmer) @endif
        </span>
    </div>
    <div class="info-row">
        <span class="info-label">Départ :</span>
        <span class="info-value">{{ $ride->pickup_address }}</span>
    </div>
    @foreach($ride->stops ?? [] as $i => $stop)
        <div class="info-row">
            <span class="info-label">Étape {{ $i + 1 }} :</span>
            <span class="info-value">{{ $stop['address'] }}</span>
        </div>
    @endforeach
    <div class="info-row">
        <span class="info-label">Arrivée :</span>
        <span class="info-value">{{ $ride->dropoff_address }}</span>
    </div>
    @if($ride->isRoundTrip() && $ride->return_scheduled_at)
        <div class="info-row">
            <span class="info-label">Retour :</span>
            <span class="info-value">{{ $ride->return_scheduled_at->format('d/m/Y à H:i') }}</span>
        </div>
    @endif
    <div class="info-row">
        <span class="info-label">Catégorie :</span>
        <span class="info-value">
            {{ $ride->category?->name }}@if($ride->vehicleBrand) — {{ $ride->vehicleBrand->name }}@endif
        </span>
    </div>
    <div class="info-row">
        <span class="info-label">Passagers / bagages :</span>
        <span class="info-value">{{ $ride->passenger_count }} pers. · {{ $ride->luggage_cabin }} cabine · {{ $ride->luggage_hold }} soute</span>
    </div>

    @if($recipient === 'client' && in_array($kind, ['booking_confirmed', 'cancelled'], true))
        <div class="divider"></div>
        <div class="info-row">
            <span class="info-label">Prix TTC :</span>
            <span class="info-value"><strong style="font-size: 18px; color: #DC2626;">{{ number_format((float) $ride->final_price, 2, ',', ' ') }} €</strong></span>
        </div>
        <div class="info-row">
            <span class="info-label">Paiement :</span>
            <span class="info-value">{{ $ride->payment_channel === 'cash' ? 'En espèces au chauffeur' : 'Carte bancaire' }}</span>
        </div>
    @endif

    @if($recipient === 'driver')
        <div class="divider"></div>
        <div class="info-row">
            <span class="info-label">Votre rémunération :</span>
            <span class="info-value"><strong>{{ number_format((float) $ride->driver_earnings, 2, ',', ' ') }} €</strong></span>
        </div>
        @if($ride->payment_channel === 'cash')
            <div class="info-row">
                <span class="info-label">À encaisser :</span>
                <span class="info-value"><strong>{{ number_format((float) $ride->final_price, 2, ',', ' ') }} € en espèces</strong></span>
            </div>
        @endif
    @endif
</div>

@if(in_array($kind, ['driver_details', 'reminder'], true) && $recipient === 'client' && $driverUser)
    <div class="info-box">
        <h3 style="margin-top: 0;">Votre chauffeur</h3>
        <div class="info-row"><span class="info-label">Nom :</span><span class="info-value">{{ $driverUser->full_name }}</span></div>
        <div class="info-row"><span class="info-label">Téléphone :</span><span class="info-value">{{ $driverUser->phone }}</span></div>
        @if($vehicle)
            <div class="info-row">
                <span class="info-label">Véhicule :</span>
                <span class="info-value">{{ $vehicle->vehicleModel?->vehicleBrand?->name }} {{ $vehicle->vehicleModel?->name }} — {{ $vehicle->color }}</span>
            </div>
            <div class="info-row"><span class="info-label">Immatriculation :</span><span class="info-value">{{ $vehicle->license_plate }}</span></div>
        @endif
    </div>
@endif

@if(in_array($kind, ['client_details', 'reminder'], true) && $recipient === 'driver')
    <div class="info-box">
        <h3 style="margin-top: 0;">Client</h3>
        <div class="info-row"><span class="info-label">Nom :</span><span class="info-value">{{ $customer?->full_name }}</span></div>
        <div class="info-row"><span class="info-label">Téléphone :</span><span class="info-value">{{ $customer?->phone }}</span></div>
        <div class="info-row"><span class="info-label">E-mail :</span><span class="info-value">{{ $customer?->email }}</span></div>
        @if($ride->booking_for_other)
            <div class="divider"></div>
            <div class="info-row"><span class="info-label">Passager :</span><span class="info-value">{{ $ride->passenger_name }} — {{ $ride->passenger_phone }}</span></div>
        @endif
        @if($ride->customer_notes)
            <div class="info-row"><span class="info-label">Note du client :</span><span class="info-value">{{ $ride->customer_notes }}</span></div>
        @endif
    </div>
@endif

@if($recipient === 'client')
    <div class="text-center mt-20">
        <a href="{{ config('app.frontend_url') }}/mon-compte/vtc/reservations" class="button">Voir ma réservation</a>
    </div>
@endif

<div class="divider"></div>
<p class="text-muted">
    Une question ? Appelez-nous :
    @foreach($phones as $phone){{ $phone }}@if(! $loop->last) · @endif @endforeach
</p>
@endsection
