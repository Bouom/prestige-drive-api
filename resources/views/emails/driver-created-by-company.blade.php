@extends('emails.layout')

@section('title', 'Votre compte chauffeur')

@section('content')
<div class="greeting">
    Bonjour {{ $driver->first_name }},
</div>

<p>
    La société <strong>{{ $company->legal_name }}</strong> vient de créer un compte chauffeur pour vous
    sur <strong>Louer un Chauffeur Prestige</strong>. Vous pouvez dès maintenant vous connecter avec les identifiants ci-dessous.
</p>

<div class="info-box">
    <div class="info-row">
        <span class="info-label">Email :</span>
        <span class="info-value">{{ $driver->email }}</span>
    </div>
    <div class="info-row">
        <span class="info-label">Mot de passe temporaire :</span>
        <span class="info-value"><strong>{{ $password }}</strong></span>
    </div>
</div>

<p>
    Pour votre sécurité, nous vous recommandons de modifier ce mot de passe dès votre première connexion.
</p>

<div class="text-center mt-20">
    <a href="{{ config('app.frontend_url') }}/chauffeur/connexion" class="button">
        Me connecter
    </a>
</div>

<div class="divider"></div>

<p class="text-muted">
    Pour toute question, contactez {{ $company->legal_name }} ou notre équipe support.
</p>
@endsection
