@extends('emails.layout')

@section('title', 'Votre compte client')

@section('content')
<div class="greeting">
    Bonjour {{ $user->first_name }} {{ $user->last_name }},
</div>

<p>
    Un compte client a été créé pour vous sur <strong>Louer un Chauffeur Prestige</strong> par notre équipe suite à une simulation de course.
</p>

<p>
    Vous trouverez ci-dessous vos identifiants pour vous connecter à votre espace client :
</p>

<div class="info-box" style="border-left-color: #DC2626; background-color: #fef2f2;">
    <h3 style="margin-top: 0; color: #DC2626;">🔐 Vos identifiants de connexion</h3>

    <div class="info-row">
        <span class="info-label">Adresse email :</span>
        <span class="info-value"><strong>{{ $user->email }}</strong></span>
    </div>

    <div class="info-row" style="margin-top: 10px;">
        <span class="info-label">Mot de passe temporaire :</span>
        <span class="info-value">
            <code style="background-color: #e2e8f0; padding: 4px 8px; border-radius: 4px; font-size: 16px; font-weight: bold; color: #2d3748; letter-spacing: 1px;">{{ $generatedPassword }}</code>
        </span>
    </div>
</div>

<div class="info-box" style="border-left-color: #f59e0b; background-color: #fffbeb;">
    <h4 style="margin-top: 0; color: #b45309;">⚠️ Sécurité de votre compte</h4>
    <p style="margin: 0; color: #78350f; font-size: 14px;">
        Pour votre sécurité, nous vous recommandons vivement de vous connecter et de <strong>modifier votre mot de passe</strong> dès votre première connexion dans votre espace client (rubrique <em>Mon Profil &gt; Modifier mon mot de passe</em>).
    </p>
</div>

<div class="text-center mt-20">
    <a href="{{ config('app.frontend_url') }}/connexion" class="button">
        Me connecter à mon espace
    </a>
</div>

<div class="divider"></div>

<p class="text-muted">
    Vous avez également reçu par email le récapitulatif détaillé de votre simulation de course avec le calcul de votre itinéraire et les tarifs.
</p>
@endsection
