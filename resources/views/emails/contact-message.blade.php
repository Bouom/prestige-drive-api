@extends('emails.layout')

@section('title', 'Nouveau message de contact')

@section('content')
<div class="greeting">
    Nouveau message reçu depuis le formulaire de contact
</div>

<p class="text-muted">Un visiteur a envoyé une demande d'information via le site Louer un Chauffeur Prestige.</p>

<div class="info-box">
    <div class="info-row">
        <span class="info-label">Expéditeur :</span>
        <span class="info-value"><strong>{{ $contact->name }}</strong></span>
    </div>
    <div class="info-row">
        <span class="info-label">Email :</span>
        <span class="info-value"><a href="mailto:{{ $contact->email }}">{{ $contact->email }}</a></span>
    </div>
    @if($contact->phone)
    <div class="info-row">
        <span class="info-label">Téléphone :</span>
        <span class="info-value"><a href="tel:{{ $contact->phone }}">{{ $contact->phone }}</a></span>
    </div>
    @endif
    <div class="info-row">
        <span class="info-label">Sujet :</span>
        <span class="info-value"><strong>{{ $contact->subject }}</strong></span>
    </div>
    <div class="info-row">
        <span class="info-label">Date :</span>
        <span class="info-value">{{ $contact->created_at ? $contact->created_at->format('d/m/Y à H:i') : now()->format('d/m/Y à H:i') }}</span>
    </div>
</div>

<div style="margin-top: 25px; padding: 20px; background-color: #f9fafb; border-radius: 8px; border: 1px solid #e5e7eb;">
    <h3 style="margin-top: 0; margin-bottom: 12px; font-size: 15px; color: #111827; text-transform: uppercase; letter-spacing: 0.5px;">Message :</h3>
    <p style="margin: 0; white-space: pre-wrap; font-size: 14px; line-height: 1.6; color: #374151;">{{ $contact->message }}</p>
</div>

<div class="text-center mt-20" style="margin-top: 25px; text-align: center;">
    <a href="mailto:{{ $contact->email }}?subject={{ urlencode('Re: ' . $contact->subject) }}" class="button" style="display: inline-block; padding: 12px 28px; background: #DC2626; color: #ffffff !important; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 14px;">
        Répondre à {{ $contact->name }}
    </a>
</div>
@endsection
