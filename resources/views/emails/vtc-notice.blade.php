@extends('emails.layout')

@section('title', $title)

@section('content')
<div class="greeting">
    Bonjour {{ $firstName }},
</div>

<p>{{ $body }}</p>

<div class="text-center mt-20">
    <a href="{{ config('app.frontend_url') }}{{ $actionPath }}" class="button">{{ $actionLabel }}</a>
</div>
@endsection
