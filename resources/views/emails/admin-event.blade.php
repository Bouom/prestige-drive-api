@extends('emails.layout')

@section('title', $title)

@section('content')
<div class="greeting">
    Nouvel événement : {{ $title }}
</div>

<p class="text-muted">Type d'événement : <strong>{{ $eventType }}</strong></p>

<div class="info-box">
    @foreach($details as $label => $value)
    <div class="info-row">
        <span class="info-label">{{ $label }} :</span>
        <span class="info-value">{{ $value }}</span>
    </div>
    @endforeach
</div>

@if($actionUrl)
<div class="text-center mt-20">
    <a href="{{ $actionUrl }}" class="button">Voir dans l'administration</a>
</div>
@endif
@endsection
