@extends('jobs.layout')

@section('title', $job->title.($job->company ? ' — '.$job->company : '').' | '.($english ? 'Siratie Jobs' : 'وظائف سيرتي'))
@section('meta_description', $ogDescription)
@section('og_type', 'article')
@section('og_title', $job->title.($job->company ? ' — '.$job->company : ''))
@section('og_description', $ogDescription)

@if($jobPostingJsonLd !== null)
    @php($encodedJsonLd = json_encode($jobPostingJsonLd, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT))
    @if(is_string($encodedJsonLd) && $encodedJsonLd !== '')
        @push('head')
            <script type="application/ld+json">{!! $encodedJsonLd !!}</script>
        @endpush
    @endif
@endif

@section('content')
    <article class="card">
        <div style="display:flex; flex-wrap:wrap; gap:8px; margin-bottom:12px;">
            @if($atsVerified)
                <span class="chip">{{ $english ? 'Verified Direct Employer' : 'تقديم مباشر من جهة العمل' }}</span>
            @endif
            @if($job->is_remote)
                <span class="chip chip-amber">{{ $english ? 'Remote' : 'عن بُعد' }}</span>
            @endif
        </div>

        <h1 style="margin:0; font-size:24px; line-height:1.38;">{{ $job->title }}</h1>

        <div class="meta-grid">
            @if($job->company)
                <div class="meta-item">
                    <span class="meta-label">{{ $english ? 'Company' : 'جهة العمل' }}</span>
                    <span class="meta-val">{{ $job->company }}</span>
                </div>
            @endif
            @if($job->location)
                <div class="meta-item">
                    <span class="meta-label">{{ $english ? 'Location' : 'الموقع' }}</span>
                    <span class="meta-val">{{ $job->location }}</span>
                </div>
            @endif
            @if($salaryRange)
                <div class="meta-item">
                    <span class="meta-label">{{ $english ? 'Compensation' : 'الراتب' }}</span>
                    <span class="meta-val">{{ $salaryRange }}</span>
                </div>
            @endif
            @if($job->published_at)
                <div class="meta-item">
                    <span class="meta-label">{{ $english ? 'Posted' : 'تاريخ النشر' }}</span>
                    <span class="meta-val">{{ $job->published_at->toDateString() }}</span>
                </div>
            @endif
        </div>

        <div class="cta-row">
            @if($directApplyUrl)
                <a href="{{ $directApplyUrl }}" class="btn btn-primary" rel="nofollow noopener noreferrer" target="_blank">
                    {{ $applyMethod === 'email' ? ($english ? 'Apply by Email' : 'قدّم عبر البريد المباشر') : ($english ? 'Apply Directly' : 'قدّم مباشرة الآن') }}
                </a>
            @endif
            <a href="{{ $openAppUrl }}" data-app-open data-scheme="{{ $deepLinkSchemeUrl }}" class="btn btn-soft">
                {{ $english ? 'Open in Siratie App' : 'فتح في تطبيق سيرتي' }}
            </a>
            <a href="{{ $tailorUrl }}" class="btn btn-outline">
                {{ $english ? 'Tailor Your CV with AI' : 'خصّص سيرتك لهذه الوظيفة (AI)' }}
            </a>
        </div>
    </article>

    @if(!empty($job->skills_required))
        <section class="card">
            <h2 style="margin:0 0 10px; font-size:16px;">{{ $english ? 'Key Skills & ATS Keywords' : 'المهارات والكلمات المفتاحية (ATS)' }}</h2>
            <div style="display:flex; flex-wrap:wrap; gap:8px;">
                @foreach($job->skills_required as $skill)
                    <span class="chip" style="background:var(--bg); color:var(--ink);">{{ $skill }}</span>
                @endforeach
            </div>
        </section>
    @endif

    <section class="card">
        <h2 style="margin:0 0 12px; font-size:17px;">{{ $english ? 'Job Details' : 'تفاصيل الوظيفة' }}</h2>
        <div class="prose">
            {!! $descriptionHtml !!}
        </div>
    </section>

    <section class="card" style="background:var(--brand-soft); border-color:transparent;">
        <h2 style="margin:0 0 6px; font-size:18px; color:var(--brand);">{{ $english ? 'Stand Out Before You Apply' : 'ارفع فرص قبولك قبل التقديم' }}</h2>
        <p style="margin:0 0 14px; color:var(--ink); font-size:14.5px;">
            {{ $english
                ? 'Use Siratie to compare your CV against this exact job description, spot missing ATS keywords, and export a tailored Arabic or English PDF.'
                : 'استخدم تطبيق سيرتي لمطابقة سيرتك الذاتية مع هذه الوظيفة واكتشاف الكلمات المفتاحية الناقصة وتصدير سيرة احترافية متوافقة مع أنظمة ATS.' }}
        </p>
        <a href="{{ $tailorUrl }}" class="btn btn-primary">{{ $english ? 'Check CV Match in Siratie' : 'افحص توافق سيرتك الآن' }}</a>
    </section>

    @if($similarJobs->isNotEmpty())
        <section style="margin-top:20px;">
            <h2 style="font-size:17px; margin:0 0 12px;">{{ $english ? 'Similar Open Saudi Jobs' : 'وظائف مشابهة متاحة الآن' }}</h2>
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
