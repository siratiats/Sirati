@php($indexable = false)
@extends('jobs.layout')

@section('title', ($english ? 'Job Closed — Similar Saudi Jobs | Siratie' : 'الوظيفة لم تعد متاحة — وظائف مشابهة | سيرتي'))
@section('meta_description', ($english ? 'This vacancy has closed. Explore similar open Saudi jobs on Siratie.' : 'انتهى التقديم على هذه الوظيفة. تصفح أحدث الوظائف السعودية المشابهة المتاحة الآن على سيرتي.'))

@section('content')
    <section class="card">
        <span class="chip chip-amber">{{ $english ? 'Position Closed' : 'انتهى التقديم' }}</span>
        <h1 style="margin:12px 0 8px; font-size:22px;">
            {{ $job?->title ? ($english ? "{$job->title} is no longer accepting applications" : "انتهى التقديم على: {$job->title}") : ($english ? 'This job posting is no longer available' : 'هذه الوظيفة لم تعد متاحة حاليًا') }}
        </h1>
        <p style="margin:0 0 16px; color:var(--ink-muted);">
            {{ $english
                ? 'Browse similar open roles below or check your CV compatibility with Siratie before the next opening.'
                : 'تصفح الوظائف المشابهة المتاحة حاليًا بالأسفل، أو جهّز سيرتك الذاتية لتكون جاهزة لأقرب فرصة في مجالك.' }}
        </p>
        <div class="cta-row">
            <a href="/jobs" class="btn btn-primary">{{ $english ? 'Browse Open Saudi Jobs' : 'تصفح الوظائف المتاحة الآن' }}</a>
            <a href="{{ $storeUrl }}" class="btn btn-soft">{{ $english ? 'Get ATS Alerts in Siratie' : 'احصل على تنبيهات سيرتي' }}</a>
        </div>
    </section>

    @if($similarJobs->isNotEmpty())
        <section>
            <h2 style="font-size:17px; margin:0 0 12px;">{{ $english ? 'Similar Open Positions' : 'وظائف مشابهة مفتوحة الآن' }}</h2>
            @foreach($similarJobs as $related)
                <a class="job-list-item" href="{{ $related->publicPath() }}">
                    <div style="font-weight:700; font-size:15.5px;">{{ $related->title }}</div>
                    <div style="font-size:13.5px; color:var(--ink-muted); margin-top:4px;">
                        {{ implode(' · ', array_filter([$related->company, $related->location])) }}
                    </div>
                </a>
            @endforeach
        </section>
    @endif
@endsection
