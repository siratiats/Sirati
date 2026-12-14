@extends('admin.shell')

@php
    use App\Services\Admin\DashboardOverviewPresenter;
    use App\Support\AdminCharts;
    use Illuminate\Support\Facades\Route;

    $rangeLabels = $presentation['rangeLabels'];
    $rangeText = $presentation['rangeText'];
    $refreshParams = $presentation['refreshParams'];
    $liveMetricsUrl = $presentation['liveMetricsUrl'];
    $secondaryKpiLinks = $presentation['secondaryKpiLinks'];
    $secondaryOrder = $presentation['secondaryOrder'];
    $attentionAlerts = $presentation['attentionAlerts'];

    $kpis = $metrics['kpis'] ?? [];
    $activeUsersKpi = $kpis['active_users'] ?? null;
    $appDownloads = $metrics['app_downloads'] ?? ['available' => false];
    $siteVisits = $metrics['site_visits'] ?? ['available' => false];
    $educationWaitlist = $metrics['education_waitlist'] ?? ['available' => false];
    $paidVsUsers = $metrics['paid_vs_users'] ?? ['available' => false];
    $jobsPipeline = $metrics['jobs_pipeline'] ?? ['available' => false];
    $funnel = $metrics['funnel'] ?? [];
    $ai = $metrics['ai'];
    $queue = $metrics['queue'];
    $pipeline = $metrics['pipeline'];
    $activity = $metrics['activity'];
    $failures = $metrics['failures'];
    $localization = $metrics['localization'];
    $usersByCity = $metrics['users_by_city'] ?? [];
    $sparkColor = DashboardOverviewPresenter::sparkColor(...);
@endphp

@section('admin_title', 'Overview')
@section('admin_active', 'overview')
@section('admin_eyebrow', 'Operations dashboard')
@section('admin_heading', 'Overview')

@section('admin_toolbar')
    <nav class="segmented" aria-label="Date range">
        @foreach (['today' => 'Today', '7d' => '7d', '30d' => '30d'] as $key => $label)
            <a href="{{ route('admin.index', ['range' => $key]) }}" @if ($range === $key) aria-current="true" @endif>{{ $label }}</a>
        @endforeach
        <button type="button" data-custom-range-open @if ($range === 'custom') aria-current="true" @endif>Custom</button>
    </nav>
    <form method="GET" action="{{ route('admin.index') }}" class="custom-range-form custom-range-inline" @if ($range !== 'custom') hidden @endif id="custom-range-form">
        <input type="hidden" name="range" value="custom">
        <label class="sr-only" for="range-from">From date</label>
        <input id="range-from" type="date" name="from" value="{{ $from }}" aria-label="From date">
        <span class="custom-range-sep" aria-hidden="true">→</span>
        <label class="sr-only" for="range-to">To date</label>
        <input id="range-to" type="date" name="to" value="{{ $to }}" aria-label="To date">
        <button class="button button-sm" type="submit">Apply</button>
    </form>
    <span @class(['admin-updated', 'is-live-ok' => $liveMetricsUrl !== null, 'is-live-paused' => $liveMetricsUrl === null]) data-live-updated @if ($liveMetricsUrl) data-live-metrics-url="{{ $liveMetricsUrl }}" @endif>@if ($liveMetricsUrl)<span class="live-dot" aria-hidden="true"></span>@endif<span data-live-updated-text>Updated {{ $metrics['generated_at']->locale('en')->diffForHumans(null, true, true) }} ago</span></span>
    <a class="button button-secondary admin-refresh-btn" href="{{ route('admin.index', $refreshParams) }}" aria-label="Refresh metrics">
        @include('admin.partials.icon', ['name' => 'refresh', 'class' => 'icon-sm']) <span class="admin-refresh-label">Refresh</span>
    </a>
@endsection

@section('admin_content')
    @if ($attentionAlerts !== [])
        <section class="attention-strip" aria-label="Items needing attention">
            @foreach ($attentionAlerts as $alert)
                <div class="attention-item attention-{{ $alert['severity'] }}">
                    <span class="attention-item-main">
                        @include('admin.partials.icon', ['name' => 'alert', 'class' => 'icon-sm'])
                        <span class="attention-pill">{{ $alert['severity'] === 'danger' ? 'Critical' : 'Warning' }}</span>
                        <span>{{ $alert['message'] }}</span>
                    </span>
                    @if ($alert['href'])
                        <a class="attention-action" href="{{ $alert['href'] }}">
                            {{ $alert['action'] }}
                            @include('admin.partials.icon', ['name' => 'arrow-right', 'class' => 'icon-sm'])
                        </a>
                    @endif
                </div>
            @endforeach
        </section>
    @endif

    {{-- Headline Growth & Health KPIs --}}
    <section class="hero-kpi-grid" aria-label="Headline growth and health metrics for {{ $rangeText }}">
        {{-- Active users --}}
        @php
            $activeUsersHref = Route::has('admin.users.index') ? route('admin.users.index') : null;
            $activeDelta = $activeUsersKpi['delta'] ?? null;
            $activeSpark = $activeUsersKpi ? AdminCharts::sparkline($activeUsersKpi['series'] ?? []) : null;
            $activeStroke = $sparkColor($activeDelta);
        @endphp
        <article @class(['kpi kpi-hero', 'kpi-clickable' => $activeUsersHref !== null]) @if (! empty($activeUsersKpi['note'])) title="{{ $activeUsersKpi['note'] }}" @endif>
            <div class="kpi-head">
                <span class="kpi-label">
                    @include('admin.partials.icon', ['name' => 'users', 'class' => 'icon-sm'])
                    @if ($activeUsersHref)
                        <a class="kpi-stretched-link" href="{{ $activeUsersHref }}">{{ $activeUsersKpi['label'] ?? 'Active users' }} <span class="kpi-chevron" aria-hidden="true">›</span></a>
                    @else
                        {{ $activeUsersKpi['label'] ?? 'Active users' }}
                    @endif
                </span>
                @if ($activeUsersKpi && $activeDelta !== null)
                    @php $dir = $activeDelta > 0 ? 'up' : ($activeDelta < 0 ? 'down' : 'flat'); @endphp
                    <span class="delta delta-{{ $dir }}" title="vs previous {{ $range === 'today' ? 'period' : $range }}: {{ number_format($activeUsersKpi['previous'] ?? 0) }}">
                        {{ $activeDelta > 0 ? '+' : '' }}{{ number_format($activeDelta, 1) }}%
                        @if ($dir !== 'flat')
                            @include('admin.partials.icon', ['name' => $dir === 'up' ? 'arrow-up' : 'arrow-down', 'class' => 'icon-sm'])
                        @endif
                    </span>
                @elseif ($activeUsersKpi && ($activeUsersKpi['previous'] ?? null) === 0 && ($activeUsersKpi['value'] ?? 0) > 0)
                    <span class="delta delta-none" title="Nothing in the previous period">new</span>
                @endif
            </div>
            @if ($activeUsersKpi && $activeUsersKpi['value'] !== null)
                <div class="kpi-value-row">
                    <div class="kpi-value" data-countup="{{ (int) $activeUsersKpi['value'] }}" data-live-metric="active_users">{{ number_format($activeUsersKpi['value']) }}</div>
                </div>
                @if ($activeSpark)
                    <svg class="spark" viewBox="0 0 100 26" preserveAspectRatio="none" aria-hidden="true">
                        <path class="spark-area" d="{{ $activeSpark['area'] }}" fill="{{ $activeStroke }}" fill-opacity=".12"></path>
                        <path class="spark-line" d="{{ $activeSpark['line'] }}" fill="none" stroke="{{ $activeStroke }}" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" vector-effect="non-scaling-stroke"></path>
                    </svg>
                @else
                    <div class="spark-empty">Distinct active accounts</div>
                @endif
                <div class="kpi-foot-note">
                    Users with analysis, CV or job match · {{ $rangeText }}
                    @if (($activeUsersKpi['previous'] ?? null) !== null)
                        · Prev: {{ number_format((int) $activeUsersKpi['previous']) }}
                    @endif
                </div>
            @else
                <div class="kpi-value" data-live-metric="active_users">–</div>
                <div class="spark-empty">Unavailable</div>
            @endif
        </article>

        {{-- Paid vs Users conversion --}}
        @php
            $paidHref = Route::has('admin.users.index') ? route('admin.users.index', ['premium' => 'yes']) : null;
        @endphp
        <article @class(['kpi kpi-hero', 'kpi-clickable' => $paidHref !== null])>
            <div class="kpi-head">
                <span class="kpi-label">
                    @include('admin.partials.icon', ['name' => 'credit-card', 'class' => 'icon-sm'])
                    @if ($paidHref)
                        <a class="kpi-stretched-link" href="{{ $paidHref }}">Paid vs users <span class="kpi-chevron" aria-hidden="true">›</span></a>
                    @else
                        Paid vs users
                    @endif
                </span>
                @if (($paidVsUsers['available'] ?? false) && $paidVsUsers['conversion_rate'] !== null)
                    <span class="badge badge-success" data-live-metric="paid_conversion_rate" data-live-format="percent" data-live-suffix=" of total">{{ number_format($paidVsUsers['conversion_rate'], 2) }}% of total</span>
                @endif
            </div>
            @if ($paidVsUsers['available'] ?? false)
                @php $convRate = (float) ($paidVsUsers['conversion_rate'] ?? 0); @endphp
                <div class="kpi-value-row">
                    <div class="kpi-value"><span data-countup="{{ (int) $paidVsUsers['paid_users'] }}" data-live-metric="paid_users">{{ number_format($paidVsUsers['paid_users']) }}</span> <small class="kpi-denom">/ <span data-live-metric="paid_total_users">{{ number_format($paidVsUsers['total_users']) }}</span></small></div>
                </div>
                <div class="kpi-visual-slot">
                    <div class="kpi-conv-meta">
                        <span>{{ number_format($paidVsUsers['payments_in_range']) }} payments ({{ $rangeLabels[$range] }})</span>
                        <span>{{ number_format($paidVsUsers['paying_users_in_range']) }} unique payers</span>
                    </div>
                    <div class="bar-track" aria-hidden="true">
                        <span class="bar-fill ok" data-live-bar="paid_conversion_rate" style="width: {{ $convRate > 0 ? min(100, max(2, $convRate)) : 0 }}%"></span>
                    </div>
                </div>
                <div class="kpi-foot-note">
                    Active Premium users (snapshot)@if ($paidVsUsers['admin_granted_users'] > 0) · +{{ number_format($paidVsUsers['admin_granted_users']) }} admin-granted @endif
                </div>
            @else
                <div class="kpi-value" data-live-metric="paid_users">–</div>
                <div class="spark-empty">Unavailable</div>
            @endif
        </article>

        {{-- App downloads (iOS / Android) --}}
        <article class="kpi kpi-hero">
            <div class="kpi-head">
                <span class="kpi-label">@include('admin.partials.icon', ['name' => 'download', 'class' => 'icon-sm']) App downloads</span>
                @if (($appDownloads['available'] ?? false) && $appDownloads['delta'] !== null)
                    @php $dir = $appDownloads['delta'] > 0 ? 'up' : ($appDownloads['delta'] < 0 ? 'down' : 'flat'); @endphp
                    <span class="delta delta-{{ $dir }}" title="Previous period: {{ number_format($appDownloads['previous']) }}">
                        {{ $appDownloads['delta'] > 0 ? '+' : '' }}{{ number_format($appDownloads['delta'], 1) }}%
                        @if ($dir !== 'flat')
                            @include('admin.partials.icon', ['name' => $dir === 'up' ? 'arrow-up' : 'arrow-down', 'class' => 'icon-sm'])
                        @endif
                    </span>
                @endif
            </div>
            @if ($appDownloads['available'] ?? false)
                @php
                    $dlSpark = AdminCharts::sparkline($appDownloads['series'] ?? []);
                    $dlStroke = $sparkColor($appDownloads['delta'] ?? null);
                @endphp
                <div class="kpi-value-row">
                    <div class="kpi-value" data-countup="{{ (int) $appDownloads['total'] }}" data-live-metric="app_downloads">{{ number_format($appDownloads['total']) }}</div>
                    <span class="kpi-inline-split">iOS: {{ number_format($appDownloads['ios']) }} · Android: {{ number_format($appDownloads['android']) }}</span>
                </div>
                @if ($dlSpark)
                    <svg class="spark" viewBox="0 0 100 26" preserveAspectRatio="none" aria-hidden="true">
                        <path class="spark-area" d="{{ $dlSpark['area'] }}" fill="{{ $dlStroke }}" fill-opacity=".12"></path>
                        <path class="spark-line" d="{{ $dlSpark['line'] }}" fill="none" stroke="{{ $dlStroke }}" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" vector-effect="non-scaling-stroke"></path>
                    </svg>
                @endif
                <div class="kpi-foot-note">
                    All-time {{ number_format($appDownloads['all_time_total']) }}
                    @if (($appDownloads['previous'] ?? null) !== null)
                        · Prev: {{ number_format((int) $appDownloads['previous']) }}
                    @endif
                </div>
            @else
                <div class="kpi-value" data-live-metric="app_downloads">–</div>
                <div class="spark-empty">Unavailable</div>
            @endif
        </article>

        {{-- Website visits --}}
        <article class="kpi kpi-hero">
            <div class="kpi-head">
                <span class="kpi-label">@include('admin.partials.icon', ['name' => 'globe', 'class' => 'icon-sm']) Website visits</span>
                @if (($siteVisits['available'] ?? false) && $siteVisits['delta'] !== null)
                    @php $dir = $siteVisits['delta'] > 0 ? 'up' : ($siteVisits['delta'] < 0 ? 'down' : 'flat'); @endphp
                    <span class="delta delta-{{ $dir }}" title="Previous period: {{ number_format($siteVisits['previous']) }}">
                        {{ $siteVisits['delta'] > 0 ? '+' : '' }}{{ number_format($siteVisits['delta'], 1) }}%
                        @if ($dir !== 'flat')
                            @include('admin.partials.icon', ['name' => $dir === 'up' ? 'arrow-up' : 'arrow-down', 'class' => 'icon-sm'])
                        @endif
                    </span>
                @endif
            </div>
            @if ($siteVisits['available'] ?? false)
                @php
                    $visitSpark = AdminCharts::sparkline($siteVisits['series'] ?? []);
                    $visitStroke = $sparkColor($siteVisits['delta'] ?? null);
                @endphp
                <div class="kpi-value-row">
                    <div class="kpi-value" data-countup="{{ (int) $siteVisits['total'] }}" data-live-metric="site_visits">{{ number_format($siteVisits['total']) }}</div>
                    <span class="kpi-inline-split">{{ number_format($siteVisits['unique']) }} unique</span>
                </div>
                @if ($visitSpark)
                    <svg class="spark" viewBox="0 0 100 26" preserveAspectRatio="none" aria-hidden="true">
                        <path class="spark-area" d="{{ $visitSpark['area'] }}" fill="{{ $visitStroke }}" fill-opacity=".12"></path>
                        <path class="spark-line" d="{{ $visitSpark['line'] }}" fill="none" stroke="{{ $visitStroke }}" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" vector-effect="non-scaling-stroke"></path>
                    </svg>
                @endif
                <div class="kpi-foot-note">
                    Public pages · bots excluded
                    @if (($siteVisits['previous'] ?? null) !== null)
                        · Prev: {{ number_format((int) $siteVisits['previous']) }}
                    @endif
                </div>
            @else
                <div class="kpi-value" data-live-metric="site_visits">–</div>
                <div class="spark-empty">Unavailable</div>
            @endif
        </article>
    </section>

    {{-- Unified Operational Metric Strip --}}
    <section class="op-strip" aria-label="Operational metrics for {{ $rangeText }}">
        @if ($kpis === [])
            <div class="op-cell op-cell-unavailable">
                <p class="unavailable">Metrics are unavailable right now.</p>
            </div>
        @else
            @foreach ($secondaryOrder as $key)
                @if (isset($kpis[$key]))
                    @php
                        $kpi = $kpis[$key];
                        $kpiHref = $secondaryKpiLinks[$key] ?? null;
                        $kpiStroke = $sparkColor($kpi['delta'] ?? null);
                    @endphp
                    <div @class(['op-cell', 'op-cell-clickable' => $kpiHref !== null]) @if ($kpi['note']) title="{{ $kpi['note'] }}" @endif>
                        <div class="kpi-head">
                            <span class="kpi-label">
                                @if ($kpiHref)
                                    <a class="kpi-stretched-link" href="{{ $kpiHref }}">{{ $kpi['label'] }} <span class="kpi-chevron" aria-hidden="true">›</span></a>
                                @else
                                    {{ $kpi['label'] }}
                                @endif
                            </span>
                            @if ($kpi['delta'] !== null)
                                @php $direction = $kpi['delta'] > 0 ? 'up' : ($kpi['delta'] < 0 ? 'down' : 'flat'); @endphp
                                <span class="delta delta-{{ $direction }}" title="vs previous {{ $range === 'today' ? 'period' : $range }}: {{ number_format($kpi['previous']) }}">
                                    {{ $kpi['delta'] > 0 ? '+' : '' }}{{ number_format($kpi['delta'], 1) }}%
                                    @if ($direction !== 'flat')
                                        @include('admin.partials.icon', ['name' => $direction === 'up' ? 'arrow-up' : 'arrow-down', 'class' => 'icon-sm'])
                                    @endif
                                </span>
                            @elseif ($kpi['previous'] === 0 && ($kpi['value'] ?? 0) > 0)
                                <span class="delta delta-none" title="Nothing in the previous period">new</span>
                            @endif
                        </div>
                        <div class="kpi-value" @if ($kpi['value'] !== null) data-countup="{{ (int) $kpi['value'] }}" @endif data-live-metric="{{ $key }}">{{ $kpi['value'] === null ? '–' : number_format($kpi['value']) }}</div>
                        @php $spark = AdminCharts::sparkline($kpi['series']); @endphp
                        @if ($spark)
                            <svg class="spark" viewBox="0 0 100 26" preserveAspectRatio="none" aria-hidden="true">
                                <path class="spark-area" d="{{ $spark['area'] }}" fill="{{ $kpiStroke }}" fill-opacity=".12"></path>
                                <path class="spark-line" d="{{ $spark['line'] }}" fill="none" stroke="{{ $kpiStroke }}" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" vector-effect="non-scaling-stroke"></path>
                            </svg>
                        @else
                            <div class="spark-empty"> </div>
                        @endif
                    </div>
                @endif
            @endforeach
        @endif

        {{-- Education "Notify Me" waitlist --}}
        @php
            $waitlistHref = Route::has('admin.education-waitlist.index') ? route('admin.education-waitlist.index') : null;
            $waitlistSpark = ($educationWaitlist['available'] ?? false) ? AdminCharts::sparkline($educationWaitlist['series'] ?? []) : null;
            $waitlistStroke = $sparkColor($educationWaitlist['delta'] ?? null);
        @endphp
        <div @class(['op-cell op-cell-waitlist', 'op-cell-clickable' => $waitlistHref !== null])>
            <div class="kpi-head">
                <span class="kpi-label">
                    @if ($waitlistHref)
                        <a class="kpi-stretched-link" href="{{ $waitlistHref }}">Education waitlist <span class="kpi-chevron" aria-hidden="true">›</span></a>
                    @else
                        Education waitlist
                    @endif
                </span>
                @if (($educationWaitlist['available'] ?? false) && $educationWaitlist['delta'] !== null)
                    @php $dir = $educationWaitlist['delta'] > 0 ? 'up' : ($educationWaitlist['delta'] < 0 ? 'down' : 'flat'); @endphp
                    <span class="delta delta-{{ $dir }}" title="Previous period: {{ number_format($educationWaitlist['previous']) }}">
                        {{ $educationWaitlist['delta'] > 0 ? '+' : '' }}{{ number_format($educationWaitlist['delta'], 1) }}%
                        @if ($dir !== 'flat')
                            @include('admin.partials.icon', ['name' => $dir === 'up' ? 'arrow-up' : 'arrow-down', 'class' => 'icon-sm'])
                        @endif
                    </span>
                @endif
            </div>
            @if ($educationWaitlist['available'] ?? false)
                <div class="kpi-value kpi-value-inline">
                    <span data-countup="{{ (int) $educationWaitlist['in_range'] }}" data-live-metric="education_waitlist">{{ number_format($educationWaitlist['in_range']) }}</span>
                    <small class="op-sub" title="All-time waitlist signups">{{ number_format($educationWaitlist['total']) }} total</small>
                </div>
                @if ($waitlistSpark)
                    <svg class="spark" viewBox="0 0 100 26" preserveAspectRatio="none" aria-hidden="true">
                        <path class="spark-area" d="{{ $waitlistSpark['area'] }}" fill="{{ $waitlistStroke }}" fill-opacity=".12"></path>
                        <path class="spark-line" d="{{ $waitlistSpark['line'] }}" fill="none" stroke="{{ $waitlistStroke }}" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" vector-effect="non-scaling-stroke"></path>
                    </svg>
                @else
                    <div class="spark-empty">All-time: {{ number_format($educationWaitlist['total']) }}</div>
                @endif
            @else
                <div class="kpi-value" data-live-metric="education_waitlist">–</div>
                <div class="spark-empty">Unavailable</div>
            @endif
        </div>
    </section>

    <div class="overview-grid">
        <div class="stack">
            {{-- Activity chart --}}
            @php
                $cvSeries = $activity['series']['cv_analyses'] ?? [];
                $peakVal = $cvSeries !== [] ? max($cvSeries) : 0;
                $peakIdx = $peakVal > 0 ? array_search($peakVal, $cvSeries, true) : false;
                $peakLabel = ($peakIdx !== false && isset($activity['labels'][$peakIdx])) ? $activity['labels'][$peakIdx] : null;
            @endphp
            <section class="card card-flush" aria-labelledby="activity-title">
                <div class="card-head card-head-wrap">
                    <div>
                        <h2 id="activity-title">Activity trends</h2>
                        <p>CV analyses, generated CVs and job matches created {{ $rangeText }}, per {{ $metrics['window']['unit'] }}.</p>
                    </div>
                    @if ($peakVal > 0 && $peakLabel !== null)
                        <span class="badge badge-neutral">Peak CV analyses: {{ number_format($peakVal) }}/{{ $metrics['window']['unit'] }} ({{ $peakLabel }})</span>
                    @endif
                </div>
                <div class="legend" role="group" aria-label="Toggle chart series">
                    <button type="button" class="chip chip-active chip-series-teal" data-series-toggle="cv_analyses" aria-pressed="true"><span class="legend-swatch" style="background:var(--teal)"></span>CV analyses</button>
                    <button type="button" class="chip chip-active chip-series-navy" data-series-toggle="generated_cvs" aria-pressed="true"><span class="legend-swatch" style="background:var(--navy)"></span>Generated CVs</button>
                    <button type="button" class="chip chip-active chip-series-slate" data-series-toggle="job_matches" aria-pressed="true"><span class="legend-swatch legend-swatch-dashed"></span>Job matches</button>
                </div>
                @php
                    $chartW = 680; $chartH = 300;
                    $chart = AdminCharts::lineChart($activity['series'], $chartW, $chartH);
                    $labels = $activity['labels'];
                    $totalPoints = count($chart['xs']);
                    // Evenly sample up to 5 x-axis ticks across [0, totalPoints-1]
                    $tickIndices = [];
                    if ($totalPoints > 0) {
                        $desiredTicks = min(5, $totalPoints);
                        if ($desiredTicks === 1) {
                            $tickIndices = [0];
                        } else {
                            for ($t = 0; $t < $desiredTicks; $t++) {
                                $tickIndices[] = (int) round($t * ($totalPoints - 1) / ($desiredTicks - 1));
                            }
                            $tickIndices = array_values(array_unique($tickIndices));
                        }
                    }
                    $chartPoints = [];
                    foreach ($chart['xs'] as $i => $x) {
                        $chartPoints[] = [
                            'x' => round($x, 2),
                            'label' => $labels[$i] ?? '',
                            'rows' => [
                                ['CV analyses', number_format($activity['series']['cv_analyses'][$i] ?? 0), 'cv_analyses'],
                                ['Generated CVs', number_format($activity['series']['generated_cvs'][$i] ?? 0), 'generated_cvs'],
                                ['Job matches', number_format($activity['series']['job_matches'][$i] ?? 0), 'job_matches'],
                            ],
                        ];
                    }
                    $seriesTotal = array_sum(array_map('array_sum', $activity['series'] ?: [[]]));
                @endphp
                <div class="chart-wrap" tabindex="0" role="region" aria-label="Activity trends chart. Use left and right arrow keys to inspect data points." data-chart='@json($chartPoints)'>
                    <svg class="chart" viewBox="0 0 {{ $chartW }} {{ $chartH }}" role="img" aria-label="Activity chart: {{ number_format($seriesTotal) }} items {{ $rangeText }}">
                        <defs>
                            <linearGradient id="area-teal" x1="0" x2="0" y1="0" y2="1">
                                <stop offset="0%" stop-color="var(--teal)" stop-opacity=".28"></stop>
                                <stop offset="100%" stop-color="var(--teal)" stop-opacity="0"></stop>
                            </linearGradient>
                            <linearGradient id="area-navy" x1="0" x2="0" y1="0" y2="1">
                                <stop offset="0%" stop-color="var(--navy)" stop-opacity=".12"></stop>
                                <stop offset="100%" stop-color="var(--navy)" stop-opacity="0"></stop>
                            </linearGradient>
                        </defs>
                        @foreach ($chart['ticks'] as $tick)
                            <line class="grid-line" x1="{{ $chart['plot']['left'] }}" x2="{{ $chart['plot']['right'] }}" y1="{{ $tick['y'] }}" y2="{{ $tick['y'] }}"></line>
                            <text class="chart-y-tick" x="{{ $chart['plot']['left'] - 8 }}" y="{{ $tick['y'] + 4 }}" text-anchor="end">{{ $tick['label'] }}</text>
                        @endforeach
                        @php $lastXIndex = count($chart['xs']) - 1; @endphp
                        @foreach ($tickIndices as $idx)
                            @php $x = $chart['xs'][$idx] ?? 0; $isLastTick = $idx === $lastXIndex; @endphp
                            <text class="chart-x-tick" x="{{ $x }}" y="{{ $chartH - 6 }}" text-anchor="{{ $idx === 0 ? 'start' : ($isLastTick ? 'end' : 'middle') }}">{{ $labels[$idx] ?? '' }}</text>
                        @endforeach
                        @isset($chart['areas']['cv_analyses'])
                            <path class="chart-area" data-series="cv_analyses" d="{{ $chart['areas']['cv_analyses'] }}" fill="url(#area-teal)"></path>
                        @endisset
                        @isset($chart['areas']['generated_cvs'])
                            <path class="chart-area" data-series="generated_cvs" d="{{ $chart['areas']['generated_cvs'] }}" fill="url(#area-navy)"></path>
                        @endisset
                        @isset($chart['lines']['job_matches'])
                            <path class="chart-line chart-line-dashed" data-series="job_matches" d="{{ $chart['lines']['job_matches'] }}" fill="none" stroke="var(--slate)" stroke-width="2" stroke-dasharray="4 4" stroke-linejoin="round"></path>
                        @endisset
                        @isset($chart['lines']['generated_cvs'])
                            <path class="chart-line" data-series="generated_cvs" d="{{ $chart['lines']['generated_cvs'] }}" fill="none" stroke="var(--navy)" stroke-width="2.25" stroke-linejoin="round"></path>
                        @endisset
                        @isset($chart['lines']['cv_analyses'])
                            <path class="chart-line" data-series="cv_analyses" d="{{ $chart['lines']['cv_analyses'] }}" fill="none" stroke="var(--teal)" stroke-width="2.5" stroke-linejoin="round"></path>
                        @endisset
                        <line class="hover-line" x1="0" x2="0" y1="{{ $chart['plot']['top'] }}" y2="{{ $chart['plot']['bottom'] }}" visibility="hidden"></line>
                    </svg>
                    <div class="chart-tooltip" role="status" aria-live="polite" hidden></div>
                    @if (count($chart['ticks']) >= 3)
                        <div class="chart-yaxis-mobile" aria-hidden="true">
                            <span>{{ $chart['ticks'][count($chart['ticks']) - 1]['label'] }}</span>
                            <span>{{ $chart['ticks'][(int) floor(count($chart['ticks']) / 2)]['label'] }}</span>
                            <span>{{ $chart['ticks'][0]['label'] }}</span>
                        </div>
                    @endif
                    @if ($tickIndices !== [])
                        <div class="chart-axis-mobile" aria-hidden="true">
                            <span>{{ $labels[$tickIndices[0]] ?? '' }}</span>
                            <span>{{ $labels[$tickIndices[(int) floor(count($tickIndices) / 2)]] ?? '' }}</span>
                            <span>{{ $labels[$tickIndices[count($tickIndices) - 1]] ?? '' }}</span>
                        </div>
                    @endif
                    @if ($seriesTotal === 0)
                        <p class="card-note" style="margin: 0;">No activity {{ $rangeText }} yet.</p>
                    @endif
                </div>
                <div class="chart-stats">
                    <div>
                        <span>
                            @if (Route::has('admin.leads.index'))
                                <a class="stat-head-link" href="{{ route('admin.leads.index') }}">Landing leads ›</a>
                            @else
                                Landing leads
                            @endif
                        </span>
                        <strong>{{ $metrics['landing_leads'] === null ? '–' : number_format($metrics['landing_leads']) }}</strong>
                    </div>
                    <div>
                        <span>Avg analysis score</span>
                        <strong>{{ $metrics['average_analysis_score'] === null ? '–' : number_format($metrics['average_analysis_score'], 1) }}@if ($metrics['average_analysis_score'] !== null)<small class="stat-unit"> / 100</small>@endif</strong>
                    </div>
                    <div>
                        <span>AI pipeline success</span>
                        @php $finished = $pipeline['completed'] + $pipeline['failed']; @endphp
                        <strong @class(['ok' => $finished > 0 && $pipeline['failed'] === 0])>
                            {{ $finished > 0 ? number_format($pipeline['completed'] / $finished * 100, 2).'%' : '–' }}
                        </strong>
                        @if ($finished > 0)
                            <small class="stat-sub">{{ number_format($pipeline['failed']) }} failed / {{ number_format($finished) }}</small>
                        @endif
                    </div>
                </div>
            </section>

            {{-- Acquisition → Paid Funnel --}}
            @if ($funnel !== [])
                <section class="card card-flush" aria-labelledby="funnel-title">
                    <div class="card-head">
                        <div>
                            <h2 id="funnel-title">@include('admin.partials.icon', ['name' => 'funnel'])Acquisition → Paid funnel</h2>
                            <p>Bar width scaled to largest stage; badge shows ratio vs prior stage ({{ $rangeText }}).</p>
                        </div>
                        <span class="card-meta">{{ $rangeLabels[$range] }}</span>
                    </div>
                    <div class="funnel-list">
                        @foreach ($funnel as $i => $step)
                            @php
                                $stepValue = (int) ($step['value'] ?? 0);
                                $stepWidth = $stepValue > 0 ? max(2, min(100, (float) ($step['width_pct'] ?? 0))) : 0;
                                $stepRate = $step['step_rate'] ?? null;
                            @endphp
                            <div class="funnel-row">
                                <div class="funnel-row-head">
                                    <span class="funnel-step-label">{{ $step['label'] ?? '' }}</span>
                                    <span class="funnel-step-meta">
                                        <span class="funnel-step-value">{{ number_format($stepValue) }}</span>
                                        @if ($stepRate !== null)
                                            <span @class(['badge', 'badge-success' => $stepRate >= 25, 'badge-info' => $stepRate >= 10 && $stepRate < 25, 'badge-neutral' => $stepRate < 10]) title="Conversion from previous step">{{ number_format((float) $stepRate, 1) }}% of prev</span>
                                        @elseif ($i === 0)
                                            <span class="badge badge-neutral">100% baseline</span>
                                        @endif
                                    </span>
                                </div>
                                <div class="bar-track" aria-hidden="true">
                                    <span @class(['bar-fill', 'navy' => $i === 1, 'slate' => $i === 2, 'ok' => $i >= 3]) style="width: {{ $stepWidth }}%"></span>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </section>
            @endif

            {{-- Recent failures --}}
            <section class="card card-flush" aria-labelledby="failures-title">
                <div class="card-head card-head-wrap">
                    <h2 id="failures-title"><span class="dot-live" aria-hidden="true"></span>Recent failures
                        @if ($failures !== null && count($failures) > 0)
                            <span class="badge badge-danger">Latest {{ count($failures) }}</span>
                        @endif
                    </h2>
                    @if ($failures !== null && count($failures) > 0)
                        @php
                            $failureSources = collect($failures)->countBy('source');
                        @endphp
                        <div class="failure-source-summary" aria-label="Failures by source">
                            @foreach ($failureSources as $src => $cnt)
                                <span class="badge badge-neutral badge-square">{{ $src }} ×{{ $cnt }}</span>
                            @endforeach
                        </div>
                    @endif
                </div>
                @if ($failures === null)
                    <p class="card-note unavailable">Failure data is unavailable.</p>
                @elseif ($failures === [])
                    <p class="card-note">No failed queue jobs or AI requests recorded.</p>
                @else
                    <div class="table-wrap flush failures-table-wrap">
                        <table class="failures-table">
                            <thead><tr><th>Time</th><th>Operation</th><th>Source</th><th>Error</th><th class="num">Action</th></tr></thead>
                            <tbody>
                                @foreach ($failures as $failure)
                                    <tr>
                                        <td class="td-mono" data-label="Time">{{ $failure['time']?->format('M j H:i') ?? '–' }}</td>
                                        <td data-label="Operation"><span class="failure-op">@include('admin.partials.icon', ['name' => 'alert', 'class' => 'icon-sm']){{ $failure['operation'] }}</span></td>
                                        <td data-label="Source"><span @class(['badge badge-square', 'badge-violet' => $failure['kind'] === 'ai', 'badge-info' => $failure['kind'] !== 'ai'])>{{ $failure['source'] }}</span></td>
                                        <td class="td-error" data-label="Error" title="{{ $failure['error'] }}"><span class="td-error-clamp">{{ $failure['error'] }}</span></td>
                                        <td class="num td-action" data-label="Action">@if ($failure['link'])<a class="button button-secondary button-sm" href="{{ $failure['link'] }}">Investigate</a>@endif</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                <div class="card-foot">
                    <span>Latest failed queue jobs &amp; AI requests (all-time)</span>
                    <a href="{{ route('admin.health.index') }}">System health ›</a>
                </div>
            </section>

            {{-- Users by city (2-column compact card balancing left column) --}}
            <section class="card card-flush" aria-labelledby="cities-title">
                <div class="card-head">
                    <div>
                        <h2 id="cities-title">@include('admin.partials.icon', ['name' => 'globe'])Users by city</h2>
                        <p>All-time registered users · bars scaled to #1 city.</p>
                    </div>
                    <span class="card-meta">All-time · Top {{ count($usersByCity) }} cities @if ($range !== 'custom' && ($paidVsUsers['available'] ?? false) && ($paidVsUsers['total_users'] ?? 0) > 0)· {{ number_format($paidVsUsers['total_users']) }} users @endif</span>
                </div>
                <div class="city-grid">
                    @php $maxCityUsers = collect($usersByCity)->max('count') ?: 1; @endphp
                    @forelse ($usersByCity as $cityRow)
                        @php $cityShare = ($cityRow['count'] ?? 0) > 0 ? min(100, max(4, round(($cityRow['count'] / $maxCityUsers) * 100, 1))) : 0; @endphp
                        <div class="city-item">
                            <div class="lang-row-head">
                                <span class="city-label-group">
                                    <span class="lang-code">{{ strtoupper((string) ($cityRow['region'] ?? 'ksa')) }}</span>
                                    <b>{{ $cityRow['name_en'] ?: ($cityRow['name_ar'] ?: $cityRow['city_code']) }}</b>
                                    @if (! empty($cityRow['name_ar']) && $cityRow['name_ar'] !== $cityRow['name_en'])
                                        <span class="ar-inline" lang="ar" dir="rtl">{{ $cityRow['name_ar'] }}</span>
                                    @endif
                                </span>
                                <span class="num mono">{{ number_format($cityRow['count']) }}</span>
                            </div>
                            <div class="bar-track"><span class="bar-fill" style="width: {{ $cityShare }}%"></span></div>
                        </div>
                    @empty
                        <p class="muted">No user city data recorded yet.</p>
                    @endforelse
                </div>
            </section>
        </div>

        <div class="stack">
            {{-- AI usage --}}
            <section class="card card-flush" aria-labelledby="ai-title">
                <div class="card-head">
                    <h2 id="ai-title">@include('admin.partials.icon', ['name' => 'brain'])AI usage</h2>
                    <span class="card-meta">{{ $rangeLabels[$range] }}</span>
                </div>
                @if (! ($ai['available'] ?? false))
                    <p class="card-note unavailable">AI call logs are unavailable.</p>
                @else
                    @php
                        $cacheHits = (int) ($ai['cache_hits'] ?? 0);
                        $cacheRate = ($ai['calls'] ?? 0) > 0 ? round($cacheHits / $ai['calls'] * 100, 1) : null;
                        $inputTokens = (int) ($ai['input_tokens'] ?? 0);
                        $outputTokens = (int) ($ai['output_tokens'] ?? 0);
                    @endphp
                    <div class="stat-grid">
                        <div class="stat"><span>Total calls</span><strong>{{ AdminCharts::compact($ai['calls']) }}</strong></div>
                        <div class="stat" title="{{ $ai['error_rate'] !== null ? 'Failed AI calls out of total logged AI calls' : 'Failed analyses, generated CVs and job matches out of all finished ones' }}">
                            <span>{{ $ai['error_rate'] !== null ? 'Error rate' : 'Failure rate' }}</span>
                            @php $rate = $ai['error_rate'] ?? ($ai['pipeline']['failure_rate'] ?? null); @endphp
                            <strong @class(['teal' => $rate !== null && $rate < 1, 'bad' => $rate !== null && $rate >= 5])>{{ $rate === null ? '–' : number_format($rate, 2).'%' }}</strong>
                        </div>
                        <div class="stat"><span>p95 latency</span><strong>{{ AdminCharts::duration($ai['p95_ms']) }}</strong></div>
                        @if ($ai['cost'] !== null)
                            <div class="stat"><span>Est. cost</span><strong>${{ number_format($ai['cost'], 2) }}</strong></div>
                        @else
                            <div class="stat"><span>Avg latency</span><strong>{{ AdminCharts::duration($ai['avg_ms']) }}</strong></div>
                        @endif
                        <div class="stat">
                            <span>Cache hit rate</span>
                            <strong @class(['teal' => $cacheRate !== null && $cacheRate >= 20])>{{ $cacheRate === null ? '–' : number_format($cacheRate, 1).'%' }}</strong>
                            <small>{{ AdminCharts::compact($cacheHits) }} hits</small>
                        </div>
                        <div class="stat" title="Total tokens (input + output) in {{ $rangeText }}">
                            <span>Total tokens</span>
                            <strong>{{ AdminCharts::compact($inputTokens + $outputTokens) }}</strong>
                            <small>{{ AdminCharts::compact($inputTokens) }} in · {{ AdminCharts::compact($outputTokens) }} out</small>
                        </div>
                    </div>
                    @if ($ai['providers'] !== [])
                        <div class="providers">
                            @foreach ($ai['providers'] as $i => $provider)
                                <div>
                                    <div class="provider-row-head"><span>{{ ucfirst($provider['provider']) }}{{ $provider['models'] !== '' ? ' ('.$provider['models'].')' : '' }}</span><span class="num">{{ number_format($provider['share'], 0) }}%</span></div>
                                    <div class="bar-track"><span @class(['bar-fill', 'navy' => $i === 1, 'slate' => $i === 2, 'amber' => $i > 2]) style="width: {{ ($provider['share'] ?? 0) > 0 ? max(1, $provider['share']) : 0 }}%"></span></div>
                                    <div class="provider-row-meta">
                                        <span>{{ AdminCharts::compact($provider['calls']) }} calls</span>
                                        <span>avg {{ AdminCharts::duration($provider['avg_ms']) }} · p95 {{ AdminCharts::duration($provider['p95_ms'] ?? null) }}</span>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @else
                        <p class="card-note" style="margin-top: 14px;">No AI calls {{ $rangeText }}.</p>
                    @endif
                    @if ($ai['error_rate'] === null)
                        <p class="card-note">Failure rate counts failed analyses, CVs and job matches; ai_call_logs records successful calls only{{ $ai['cost'] === null ? ' and has no cost column' : '' }}.</p>
                    @else
                        <p class="card-note">Error rate = failed AI calls / total AI calls (pipeline success tracks end-to-end jobs){{ $ai['cost'] === null ? '; cost not configured' : '' }}.</p>
                    @endif
                @endif
            </section>

            {{-- Jobs & Gemini Pipeline --}}
            <section class="card card-flush" aria-labelledby="jobs-pipeline-title">
                <div class="card-head">
                    <h2 id="jobs-pipeline-title">@include('admin.partials.icon', ['name' => 'briefcase'])Jobs &amp; Gemini pipeline</h2>
                    @if (Route::has('admin.jobs.index'))
                        <a class="card-meta button-link" href="{{ route('admin.jobs.index') }}">Jobs ›</a>
                    @endif
                </div>
                @if ($jobsPipeline['available'] ?? false)
                    @php
                        $budgetUsed = (int) ($jobsPipeline['daily_budget_used'] ?? 0);
                        $budgetLimit = max(0, (int) ($jobsPipeline['daily_budget_limit'] ?? 0));
                        $budgetPct = $budgetLimit > 0 ? min(100, round($budgetUsed / $budgetLimit * 100, 1)) : 0;
                        $generalShare = $jobsPipeline['general_share'] ?? null;
                    @endphp
                    <div class="stat-grid">
                        <div class="stat">
                            <span>Active jobs</span>
                            <strong>{{ number_format((int) ($jobsPipeline['active_published'] ?? 0)) }}</strong>
                        </div>
                        <div class="stat">
                            <span>Imported ({{ $rangeLabels[$range] }})</span>
                            <strong>{{ number_format((int) ($jobsPipeline['imported_in_range'] ?? 0)) }}</strong>
                        </div>
                        <div class="stat">
                            <span>Enriched ({{ $rangeLabels[$range] }})</span>
                            <strong data-live-metric="jobs_enriched_in_range">{{ number_format((int) ($jobsPipeline['gemini_enriched_in_range'] ?? 0)) }}</strong>
                            <small>{{ number_format((int) ($jobsPipeline['gemini_enriched_total'] ?? 0)) }} all-time</small>
                        </div>
                        <div class="stat">
                            <span>Rejected non-jobs</span>
                            <strong>{{ number_format((int) ($jobsPipeline['gemini_rejected_total'] ?? 0)) }}</strong>
                            <small>all-time</small>
                        </div>
                    </div>

                    <div class="jobs-budget">
                        @if ($generalShare !== null)
                            <div class="jobs-share-row">
                                <span>Uncategorized (general) share</span>
                                <span @class(['badge', 'badge-warning' => $generalShare >= 25, 'badge-success' => $generalShare < 25])>{{ number_format((float) $generalShare, 1) }}% of active</span>
                            </div>
                        @endif
                        <div>
                            <div class="provider-row-head">
                                <span>Daily Gemini budget</span>
                                <span class="num mono">{{ number_format($budgetUsed) }} / {{ number_format($budgetLimit) }} calls</span>
                            </div>
                            <div class="bar-track" aria-hidden="true">
                                <span @class(['bar-fill', 'danger' => $budgetPct >= 95, 'amber' => $budgetPct >= 80 && $budgetPct < 95]) style="width: {{ $budgetUsed > 0 ? max(2, $budgetPct) : 0 }}%"></span>
                            </div>
                        </div>
                    </div>

                    <div class="jobs-pipeline-foot">
                        <span>{{ $budgetLimit > 0 ? number_format(max(0, $budgetLimit - $budgetUsed)).' calls left today ('.number_format($budgetPct, 0).'% used)' : 'No daily cap configured' }}</span>
                        @if (Route::has('admin.jobs.enrich-gemini'))
                            <form method="POST" action="{{ route('admin.jobs.enrich-gemini') }}" data-loading-form>
                                @csrf
                                <button class="button button-teal button-sm" type="submit" data-loading-button>
                                    @include('admin.partials.icon', ['name' => 'sparkles', 'class' => 'icon-sm'])
                                    <span data-loading-label>Enrich jobs now</span>
                                </button>
                            </form>
                        @endif
                    </div>
                @else
                    <p class="card-note unavailable">Jobs pipeline metrics are unavailable.</p>
                @endif
            </section>

            {{-- Queue --}}
            <section class="card card-flush" aria-labelledby="queue-title">
                <div class="card-head">
                    <h2 id="queue-title">@include('admin.partials.icon', ['name' => 'layers'])Queue</h2>
                    @if ($queue['heartbeat_age_seconds'] !== null)
                        <span @class(['badge badge-dot', 'badge-success' => $queue['heartbeat_age_seconds'] <= (int) config('health.queue.max_age_seconds', 120), 'badge-warning' => $queue['heartbeat_age_seconds'] > (int) config('health.queue.max_age_seconds', 120)])>Worker {{ AdminCharts::age($queue['heartbeat_age_seconds']) }} ago</span>
                    @else
                        <span class="badge badge-neutral">{{ $queue['connection'] === $queue['driver'] ? ucfirst((string) $queue['driver']).' queue' : $queue['connection'].' · '.($queue['driver'] ?? 'unknown') }}</span>
                    @endif
                </div>
                <div class="queue-stats">
                    <div @class(['stat stat-center', 'stat-warn' => ($queue['pending'] ?? 0) > 0])><span>Pending</span><strong data-live-metric="queue_pending">{{ $queue['available'] ? number_format($queue['pending']) : '–' }}</strong></div>
                    <div class="stat stat-center"><span>Oldest job</span><strong>{{ $queue['available'] ? AdminCharts::age($queue['oldest_age_seconds']) : '–' }}</strong><small>max {{ (int) config('health.queue.max_age_seconds', 120) }}s</small></div>
                    <div @class(['stat stat-center', 'stat-bad' => ($queue['failed'] ?? 0) > 0])><span>Failed</span><strong data-live-metric="queue_failed">{{ $queue['failed'] === null ? '–' : number_format($queue['failed']) }}</strong></div>
                </div>
                <div class="queue-foot">
                    @php
                        $queueMaxAge = (int) config('health.queue.max_age_seconds', 120);
                        $queueIsLive = $queue['heartbeat_age_seconds'] !== null && $queue['heartbeat_age_seconds'] <= $queueMaxAge;
                    @endphp
                    <span>
                        @if (! $queue['available'])
                            Queue unavailable{{ $queue['error'] ? ': '.$queue['error'] : '' }}
                        @elseif ($queue['inline'])
                            {{ $queue['driver'] }} driver: jobs run inline
                        @elseif ($queue['connection'] === $queue['driver'])
                            {{ ucfirst((string) $queue['driver']) }} queue{{ $queueIsLive ? ' · live' : '' }}
                        @else
                            {{ $queue['connection'] }} · {{ $queue['driver'] }}{{ $queueIsLive ? ' · live' : '' }}
                        @endif
                    </span>
                    @if (($queue['failed'] ?? 0) > 0)
                        <form method="POST" action="{{ route('admin.health.failed.retry-all') }}" data-confirm="Retry all {{ $queue['failed'] }} failed jobs?">
                            @csrf
                            <button class="button button-danger button-sm" type="submit">@include('admin.partials.icon', ['name' => 'retry', 'class' => 'icon-sm']) Retry all ({{ $queue['failed'] }})</button>
                        </form>
                    @endif
                </div>
            </section>

            {{-- Localization (compact card in right rail for natural column balance) --}}
            @if ($localization !== null)
                <section class="card card-flush" aria-labelledby="l10n-title">
                    <div class="card-head">
                        <h2 id="l10n-title">@include('admin.partials.icon', ['name' => 'languages'])Localization</h2>
                        @if ($localization['total_keys'] !== null)
                            <span class="card-meta">{{ number_format($localization['total_keys']) }} keys</span>
                        @endif
                    </div>
                    <div class="lang-list">
                        @forelse ($localization['languages'] as $language)
                            @php
                                $totalKeys = (int) ($localization['total_keys'] ?? 0);
                                $publishedKeys = $language['published'] !== null ? (int) $language['published'] : null;
                                $coverage = $totalKeys > 0 && $publishedKeys !== null ? min(100, $publishedKeys / $totalKeys * 100) : null;
                                $missingKeys = $totalKeys > 0 && $publishedKeys !== null ? max(0, $totalKeys - $publishedKeys) : 0;
                            @endphp
                            <div>
                                <div class="lang-row-head">
                                    <span><span class="lang-code">{{ strtoupper($language['code']) }}</span>@if (Route::has('admin.labels.index'))<a class="lang-link" href="{{ route('admin.labels.index', ['lang' => $language['code']]) }}"><b>{{ $language['name'] }}</b></a>@else<b>{{ $language['name'] }}</b>@endif @if (! $language['enabled']) <span class="muted">(disabled)</span>@endif</span>
                                    <span class="lang-row-right">
                                        @if ($missingKeys > 0 && Route::has('admin.labels.index'))
                                            <a class="badge badge-warning" href="{{ route('admin.labels.index', ['lang' => $language['code'], 'filter' => 'missing']) }}">{{ number_format($missingKeys) }} missing</a>
                                        @endif
                                        <span class="num mono">{{ $coverage === null ? '–' : round($coverage, 1).'%' }}</span>
                                    </span>
                                </div>
                                @if ($coverage !== null)
                                    <div class="bar-track"><span @class(['bar-fill', 'amber' => $coverage < 90]) style="width: {{ $coverage > 0 ? max(1, $coverage) : 0 }}%"></span></div>
                                    <div class="provider-row-meta"><span>{{ number_format($publishedKeys) }} / {{ number_format($totalKeys) }} strings</span><span>{{ strtoupper($language['direction']) }}{{ $language['version'] !== null ? ' · v'.$language['version'] : '' }}</span></div>
                                @endif
                            </div>
                        @empty
                            <p class="muted">No languages yet.</p>
                        @endforelse
                    </div>
                    @if (Route::has('admin.labels.index'))
                        <a class="card-action" href="{{ route('admin.labels.index') }}">Manage strings &amp; labels @include('admin.partials.icon', ['name' => 'arrow-right'])</a>
                    @else
                        <div style="height: 18px;"></div>
                    @endif
                </section>
            @endif
        </div>
    </div>

    <dialog class="admin-drawer admin-sheet-dialog" id="admin-custom-range-dialog" closedby="any" aria-labelledby="custom-range-title">
        <div class="drawer-body">
            <div class="drawer-header">
                <div>
                    <h2 id="custom-range-title">Custom date range</h2>
                    <p class="muted">Filter overview metrics between two dates.</p>
                </div>
                <button class="drawer-close" type="button" data-custom-range-close aria-label="Close date range dialog">Close</button>
            </div>
            <form method="GET" action="{{ route('admin.index') }}" class="custom-range-sheet-form">
                <input type="hidden" name="range" value="custom">
                <div class="grid grid-2">
                    <label for="sheet-range-from">
                        <span>From date</span>
                        <input id="sheet-range-from" type="date" name="from" value="{{ $from }}" required>
                    </label>
                    <label for="sheet-range-to">
                        <span>To date</span>
                        <input id="sheet-range-to" type="date" name="to" value="{{ $to }}" required>
                    </label>
                </div>
                <div class="confirm-dialog-actions">
                    <button class="button button-secondary" type="button" data-custom-range-close>Cancel</button>
                    <button class="button button-teal" type="submit">Apply</button>
                </div>
            </form>
        </div>
    </dialog>
@endsection
