@extends('emails.layout')

@section('title', 'Demande de compte société')

@section('content')
<div class="greeting">
    Bonjour {{ $company->representative_name }},
</div>

<p>
    Après examen de votre dossier, nous ne sommes malheureusement pas en mesure de valider
    le compte société <strong>{{ $company->legal_name }}</strong> sur <strong>Louer un Chauffeur Prestige</strong> pour le moment.
</p>

<div class="info-box" style="border-left-color: #dc3545;">
    <h3 style="margin-top: 0; color: #dc3545;">Motif du refus</h3>
    <p style="margin: 0;">{{ $reason }}</p>
</div>

<p>
    Vous pouvez mettre à jour les informations et documents de votre société depuis votre espace,
    puis soumettre à nouveau votre dossier pour une nouvelle vérification.
</p>

<div class="text-center mt-20">
    <a href="{{ config('app.frontend_url') }}/mon-compte/societe/profil" class="button">
        Mettre à jour mon dossier
    </a>
</div>

<div class="divider"></div>

<p class="text-muted">
    Pour toute question sur cette décision, contactez notre équipe support.
</p>
@endsection
