@extends('admin.shell')

@section('admin_title', 'Education waitlist')
@section('admin_active', 'education-waitlist')
@section('admin_eyebrow', 'Notify me requests')
@section('admin_heading', 'Education waitlist')
@section('admin_description', 'Users who tapped "Notify me" on the Education tab inside the mobile app. Each user can register once.')

@section('admin_actions')
    <a class="button button-secondary" href="{{ route('admin.education-waitlist.export', array_filter($filters)) }}">
        @include('admin.partials.icon', ['name' => 'download', 'class' => 'icon-sm']) Export CSV
    </a>
    <a class="button button-secondary" href="{{ route('admin.index') }}">Back to overview</a>
@endsection

@section('admin_content')
    <section class="status-grid" aria-label="Education waitlist totals">
        <article class="kpi">
            <div class="kpi-head">
                <span class="kpi-label">Total requests</span>
                <span class="badge badge-info">All time</span>
            </div>
            <div class="kpi-value">{{ number_format($summary['total']) }}</div>
            <div class="spark-empty">Unique registered users</div>
        </article>
        <article class="kpi">
            <div class="kpi-head">
                <span class="kpi-label">iOS</span>
                <span class="badge badge-neutral">Apple</span>
            </div>
            <div class="kpi-value">{{ number_format($summary['ios']) }}</div>
            <div class="spark-empty">{{ $summary['total'] > 0 ? round($summary['ios'] / $summary['total'] * 100, 1).'%' : '0%' }} of waitlist</div>
        </article>
        <article class="kpi">
            <div class="kpi-head">
                <span class="kpi-label">Android</span>
                <span class="badge badge-success">Google</span>
            </div>
            <div class="kpi-value">{{ number_format($summary['android']) }}</div>
            <div class="spark-empty">{{ $summary['total'] > 0 ? round($summary['android'] / $summary['total'] * 100, 1).'%' : '0%' }} of waitlist</div>
        </article>
    </section>

    @php
        $topRegionsList = collect($topRegions ?? [])->map(function ($row) {
            return [
                'region' => is_array($row) ? ($row['region'] ?? '') : ($row->region ?? ''),
                'total' => (int) (is_array($row) ? ($row['total'] ?? 0) : ($row->total ?? 0)),
            ];
        })->filter(fn (array $row) => $row['total'] > 0)->values();
        $maxRegionTotal = max(1, (int) ($topRegionsList->max('total') ?? 1));
    @endphp
    @if ($topRegionsList->isNotEmpty())
        <section class="card card-flush" aria-labelledby="top-regions-title">
            <div class="card-head">
                <h2 id="top-regions-title">@include('admin.partials.icon', ['name' => 'globe'])Top regions</h2>
                <span class="card-meta">{{ $topRegionsList->count() }} {{ $topRegionsList->count() === 1 ? 'region' : 'regions' }}</span>
            </div>
            <div class="region-bars">
                @foreach ($topRegionsList as $i => $row)
                    @php
                        $pctOfTotal = ($summary['total'] ?? 0) > 0 ? round($row['total'] / $summary['total'] * 100, 1) : 0;
                        $barWidth = max(2, min(100, round($row['total'] / $maxRegionTotal * 100, 1)));
                    @endphp
                    <div>
                        <div class="funnel-row-head">
                            <span class="funnel-step-label">{{ $row['region'] !== '' ? $row['region'] : 'Unspecified' }}</span>
                            <span class="funnel-step-meta">
                                <span class="funnel-step-value">{{ number_format($row['total']) }}</span>
                                <span class="badge badge-neutral">{{ number_format($pctOfTotal, 1) }}%</span>
                            </span>
                        </div>
                        <div class="bar-track" aria-hidden="true">
                            <span @class(['bar-fill', 'navy' => $i === 1, 'slate' => $i >= 2]) style="width: {{ $barWidth }}%"></span>
                        </div>
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    <section class="card">
        <div class="admin-section-header">
            <div>
                <h2>Waitlist requests</h2>
                <p class="muted">{{ number_format($entries->total()) }} {{ $entries->total() === 1 ? 'request' : 'requests' }} matched.</p>
            </div>
        </div>

        <form method="GET" action="{{ route('admin.education-waitlist.index') }}" class="filter-panel">
            <div class="filter-row">
                <label>Search
                    <input name="q" value="{{ $filters['q'] }}" placeholder="Name, phone, email, or region">
                </label>
                <label>Device OS
                    <select name="platform">
                        <option value="">All platforms</option>
                        <option value="ios" @selected($filters['platform'] === 'ios')>iOS</option>
                        <option value="android" @selected($filters['platform'] === 'android')>Android</option>
                        <option value="web" @selected($filters['platform'] === 'web')>Web</option>
                        <option value="unknown" @selected($filters['platform'] === 'unknown')>Unknown</option>
                    </select>
                </label>
                <label>From
                    <input type="date" name="from" value="{{ $filters['from'] }}">
                </label>
                <label>To
                    <input type="date" name="to" value="{{ $filters['to'] }}">
                </label>
            </div>
            <div class="filter-actions">
                <button class="button" type="submit">Apply filters</button>
                <a class="button button-secondary" href="{{ route('admin.education-waitlist.index') }}">Clear</a>
            </div>
        </form>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Phone</th>
                        <th>Email</th>
                        <th>Region</th>
                        <th>Device OS</th>
                        <th>Date</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($entries as $entry)
                        <tr>
                            <td>
                                @if ($entry->user_id && Route::has('admin.users.show'))
                                    <a class="button-link" href="{{ route('admin.users.show', $entry->user_id) }}">{{ $entry->name }}</a>
                                @else
                                    {{ $entry->name }}
                                @endif
                            </td>
                            <td class="td-mono" dir="ltr">{{ $entry->phone ?: '–' }}</td>
                            <td class="td-mono">{{ $entry->email }}</td>
                            <td>{{ $entry->region ?: '–' }}</td>
                            <td>
                                @if ($entry->platform === 'ios')
                                    <span class="badge badge-neutral">iOS</span>
                                @elseif ($entry->platform === 'android')
                                    <span class="badge badge-success">Android</span>
                                @elseif ($entry->platform === 'web')
                                    <span class="badge badge-info">Web</span>
                                @else
                                    <span class="badge badge-neutral">{{ ucfirst((string) $entry->platform) }}</span>
                                @endif
                            </td>
                            <td class="td-mono">{{ $entry->created_at?->format('Y-m-d H:i') ?? '–' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6">No education "Notify me" requests have been submitted yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="pagination-wrap">{{ $entries->links('admin.partials.pagination') }}</div>
    </section>
@endsection
