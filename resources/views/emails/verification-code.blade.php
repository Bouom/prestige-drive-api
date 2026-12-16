@extends('emails.layout')

@section('title', 'Vérification de votre adresse email')

@section('content')
<div class="greeting">
    Bonjour,
</div>

<p>
    Veuillez utiliser le code de vérification ci-dessous pour valider votre adresse email sur <strong>Louer un Chauffeur Prestige</strong> :
</p>

<div class="text-center" style="margin: 25px 0;">
    <span style="display: inline-block; background-color: #fef2f2; border: 2px solid #DC2626; color: #DC2626; font-family: monospace; font-size: 28px; font-weight: bold; letter-spacing: 6px; padding: 12px 24px; border-radius: 8px;">
        {{ $code }}
    </span>
</div>

<div class="info-box">
    <p style="margin: 0; font-size: 13px;">
        ⏱️ Ce code de sécurité est valable pendant <strong>2 heures</strong>. Ne le partagez avec personne.
    </p>
</div>

<p class="text-muted">
    Si vous n'avez pas demandé ce code, vous pouvez ignorer cet email en toute sécurité.
</p>
@endsection