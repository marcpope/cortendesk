@extends('self-service.layout')

@section('title', $title)

@section('body')
    <main class="ss-wrap ss-msg" role="main">
        <i class="{{ $icon }}" aria-hidden="true"></i>
        <h1>{{ $title }}</h1>
        <p class="ss-sub">{{ $message }}</p>
    </main>
@endsection
