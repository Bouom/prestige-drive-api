@extends('emails.layout')

@section('title', $title)

@section('content')
<div class="greeting">
    Bonjour {{ $firstName }},
</div>

<p>{{ $body }}</p>

<div class="text-center mt-20">
    <a href="{{ config('app.frontend_url') }}/mon-compte" class="button">Mon espace</a>
</div>

<div class="divider"></div>
<p class="text-muted">
    Une question ? @foreach($phones as $phone){{ $phone }}@if(! $loop->last) · @endif @endforeach
</p>
@endsection
