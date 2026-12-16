@extends('emails.layout')

@section('title', 'Demande de compte chauffeur')

@section('content')
<div class="greeting">
    Bonjour {{ $driver->first_name }},
</div>

<p>
    Après examen de votre dossier, nous ne sommes malheureusement pas en mesure de valider
    votre compte chauffeur sur <strong>Louer un Chauffeur Prestige</strong> pour le moment.
</p>

<div class="info-box" style="border-left-color: #dc3545;">
    <h3 style="margin-top: 0; color: #dc3545;">Motif du refus</h3>
    <p style="margin: 0;">{{ $reason }}</p>
</div>

<p>
    Vous pouvez mettre à jour vos informations et documents depuis votre espace chauffeur,
    puis soumettre à nouveau votre dossier pour une nouvelle vérification.
</p>

<div class="text-center mt-20">
    <a href="{{ config('app.frontend_url') }}/mon-compte/information-bancaire" class="button">
        Mettre à jour mon dossier
    </a>
</div>

<div class="divider"></div>

<p class="text-muted">
    Pour toute question sur cette décision, contactez notre équipe support.
</p>
@endsection
