@extends('emails.layout')

@section('title', 'PV reçu pour une de vos courses')

@section('content')
    <div class="greeting">
        Bonjour {{ $driver?->first_name }},
    </div>

    <p>
        Un procès-verbal nous a été transmis pour une course que vous avez effectuée.
        Nous avons vérifié les informations du PV avec celles de la réservation.
    </p>

    <div class="info-box">
        <h3 style="margin-top: 0; color: #DC2626;">📄 Détails du PV</h3>

        @if($violation->ticket_number)
        <div class="info-row">
            <span class="info-label">N° de PV :</span>
            <span class="info-value"><strong>{{ $violation->ticket_number }}</strong></span>
        </div>
        @endif

        <div class="info-row">
            <span class="info-label">Type d'infraction :</span>
            <span class="info-value">
                {{ match($violation->violation_type) {
                    'speeding' => 'Excès de vitesse',
                    'parking' => 'Stationnement',
                    'red_light' => 'Feu rouge',
                    default => 'Autre',
                } }}
            </span>
        </div>

        <div class="info-row">
            <span class="info-label">Date de l'infraction :</span>
            <span class="info-value">{{ $violation->violation_date->format('d/m/Y à H:i') }}</span>
        </div>

        @if($violation->location)
        <div class="info-row">
            <span class="info-label">Lieu :</span>
            <span class="info-value">{{ $violation->location }}</span>
        </div>
        @endif

        <div class="info-row">
            <span class="info-label">💰 Montant de l'amende :</span>
            <span class="info-value"><strong>{{ number_format((float) $violation->fine_amount, 2) }} €</strong></span>
        </div>

        <div class="divider"></div>

        <div class="info-row">
            <span class="info-label">Course concernée :</span>
            <span class="info-value">{{ $ride?->booking_reference }}</span>
        </div>

        @if($ride?->started_at)
        <div class="info-row">
            <span class="info-label">Période de la course :</span>
            <span class="info-value">
                {{ $ride->started_at->format('d/m/Y H:i') }} → {{ $ride->completed_at?->format('H:i') ?? 'en cours' }}
            </span>
        </div>
        @endif
    </div>

    <div class="text-center mt-20">
        <a href="{{ config('app.frontend_url') }}/driver/pv/{{ $violation->uuid }}" class="button">
            Consulter le PV
        </a>
    </div>

    <p class="text-muted" style="margin-top: 20px;">
        Si vous contestez ce PV, répondez à cet email ou contactez l'administration
        depuis votre espace chauffeur.
    </p>
@endsection
