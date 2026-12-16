@extends('emails.layout')

@section('title', 'Réinitialisation de mot de passe')

@section('content')
<div class="greeting">
    Bonjour,
</div>

<p>
    Vous avez demandé la réinitialisation de votre mot de passe sur <strong>Louer un Chauffeur Prestige</strong>.
    Utilisez le code suivant pour continuer la procédure :
</p>

<div class="text-center" style="margin: 25px 0;">
    <span style="display: inline-block; background-color: #fef2f2; border: 2px solid #DC2626; color: #DC2626; font-family: monospace; font-size: 28px; font-weight: bold; letter-spacing: 6px; padding: 12px 24px; border-radius: 8px;">
        {{ $code }}
    </span>
</div>

<div class="info-box">
    <p style="margin: 0; font-size: 13px;">
        ⏱️ Ce code de sécurité expire dans <strong>2 heures</strong>. Ne le communiquez à personne.
    </p>
</div>

<p class="text-muted">
    Si vous n'êtes pas à l'origine de cette demande, vous pouvez ignorer cet email en toute sécurité.
</p>
@endsection
