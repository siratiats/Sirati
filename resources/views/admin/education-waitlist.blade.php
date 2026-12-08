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
        <div class="pagination-wrap">{{ $entries->links() }}</div>
    </section>
@endsection
