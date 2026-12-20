@extends('layouts.sirati')

@php
    $titles = [
        'ar' => 'الخدمة غير متاحة مؤقتاً',
        'en' => 'Service temporarily unavailable',
    ];
    $messages = [
        'ar' => \App\Services\I18n\ServerText::t('serverErrorUnavailable', [], 'ar'),
        'en' => \App\Services\I18n\ServerText::t('serverErrorUnavailable', [], 'en'),
    ];
@endphp

@section('title', $titles['en'].' | Siratie')

@section('content')
    {{-- Rendered on HTTP 503 without exposing exception details or configuration state. --}}
    <section class="hero-card" dir="rtl" lang="ar">
        <h1>{{ $titles['ar'] }}</h1>
        <p>{{ $messages['ar'] }}</p>
    </section>

    <section class="card" dir="ltr" lang="en" style="margin-top: 18px;">
        <h2>{{ $titles['en'] }}</h2>
        <p>{{ $messages['en'] }}</p>
    </section>
@endsection
