@extends('jobs.layout')

@section('title', $heading)
@section('meta_description', $subtitle)
@section('og_title', $heading)
@section('og_description', $subtitle)

@section('content')
    <section class="card">
        <h1 style="margin:0 0 8px; font-size:24px; line-height:1.35;">{{ $heading }}</h1>
        <p style="margin:0 0 14px; color:var(--ink-muted); font-size:15px;">{{ $subtitle }}</p>

        <form method="GET" action="/jobs" style="display:flex; gap:8px; flex-wrap:wrap;">
            <input
                type="search"
                name="q"
                value="{{ $searchQuery }}"
                aria-label="{{ $english ? 'Search jobs' : 'ابحث في الوظائف' }}"
                placeholder="{{ $english ? 'Search job title, company, or city...' : 'ابحث بالمسمى الوظيفي أو الشركة أو المدينة...' }}"
                style="flex:1 1 220px; min-height:44px; padding:10px 14px; border-radius:999px; border:1px solid #C8D4D0; font-family:inherit; font-size:14.5px;"
            >
            <button type="submit" class="btn btn-primary">{{ $english ? 'Search' : 'بحث' }}</button>
        </form>

        @if(!empty($cityLinks))
            <div style="display:flex; flex-wrap:wrap; gap:8px; margin-top:14px;">
                <a href="/jobs" class="chip" style="{{ $activeCity === '' && $activeCategory === '' ? '' : 'background:var(--bg); color:var(--ink);' }}">
                    {{ $english ? 'All Cities' : 'كل المدن' }}
                </a>
                @foreach($cityLinks as $hub)
                    <a href="/jobs/city/{{ $hub['code'] }}" class="chip" style="{{ $activeCity === $hub['code'] ? '' : 'background:var(--bg); color:var(--ink);' }}">
                        {{ $hub['label'] }} ({{ $hub['count'] }})
                    </a>
                @endforeach
            </div>
        @endif

        @if(!empty($categoryLinks))
            <div style="display:flex; flex-wrap:wrap; gap:8px; margin-top:10px;">
                @foreach($categoryLinks as $hub)
                    <a href="/jobs/category/{{ $hub['code'] }}" class="chip" style="{{ $activeCategory === $hub['code'] ? '' : 'background:var(--bg); color:var(--ink-muted);' }}">
                        {{ $english ? $hub['label_en'] : $hub['label_ar'] }}
                    </a>
                @endforeach
            </div>
        @endif
    </section>

    @forelse($jobs as $item)
        <a class="job-list-item" href="{{ $item->publicPath() }}">
            <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:10px; flex-wrap:wrap;">
                <div style="font-weight:700; font-size:16.5px;">{{ $item->title }}</div>
                @if($item->isAtsVerifiedForSeo())
                    <span class="chip" style="font-size:12px;">{{ $english ? 'Direct ATS' : 'تقديم مباشر' }}</span>
                @endif
            </div>
            <div style="font-size:14px; color:var(--ink-muted); margin-top:6px;">
                {{ implode(' · ', array_filter([$item->company, $item->location, $item->published_at?->toDateString()])) }}
            </div>
        </a>
    @empty
        <div class="card">
            <p style="margin:0;">{{ $english ? 'No active jobs match this filter right now.' : 'لا توجد وظائف متاحة لهذا الفلتر حاليًا.' }}</p>
        </div>
    @endforelse

    @if($jobs->hasPages())
        <nav style="display:flex; justify-content:space-between; margin:16px 0;">
            @if($jobs->onFirstPage())
                <span></span>
            @else
                <a class="btn btn-outline btn-sm" href="{{ $jobs->previousPageUrl() }}">{{ $english ? 'Previous' : 'السابق' }}</a>
            @endif
            @if($jobs->hasMorePages())
                <a class="btn btn-outline btn-sm" href="{{ $jobs->nextPageUrl() }}">{{ $english ? 'Next' : 'التالي' }}</a>
            @endif
        </nav>
    @endif
@endsection
