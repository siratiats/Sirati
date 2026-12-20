@extends('admin.shell')

@section('admin_title', 'Notifications')
@section('admin_active', 'notifications')
@section('admin_eyebrow', 'Engagement')
@section('admin_heading', 'Push notifications')
@section('admin_description', 'Compose and send custom push notifications to app users via Firebase Cloud Messaging.')

@section('admin_actions')
    <button class="button" type="button" data-open-dialog="notification-compose-dialog">Send notification</button>
    <a class="button button-secondary" href="{{ route('admin.index') }}">Back to overview</a>
@endsection

@section('admin_content')
    <x-admin.dialog
        id="notification-compose-dialog"
        title="Compose push notification"
        subtitle="Delivered to users with an active device token. Sending is queued, so keep a queue worker running."
    >
            <form method="POST" action="{{ route('admin.notifications.send') }}" data-loading-form id="notification-compose-form" data-count-url="{{ route('admin.notifications.count') }}">
                @csrf
                <div class="grid grid-2">
                    <label>Title (Arabic / Default)<input name="title" required maxlength="180" placeholder="e.g. وظائف جديدة في الرياض"></label>
                    <label>Title (English, optional)<input name="title_en" maxlength="180" placeholder="e.g. New jobs in Riyadh"></label>
                </div>
                <div class="grid grid-2">
                    <label>Message (Arabic / Default)<textarea name="body" required maxlength="1000" placeholder="Write the notification body shown to the user."></textarea></label>
                    <label>Message (English, optional)<textarea name="body_en" maxlength="1000" placeholder="Optional English body for EN users."></textarea></label>
                </div>

                <div class="grid grid-3">
                    <label>Target city (optional)
                        <select name="target_city" data-target-city>
                            <option value="">All cities</option>
                            @foreach ($cities ?? [] as $city)
                                <option value="{{ $city->slug ?? $city->code }}">
                                    {{ $city->name_ar }} · {{ $city->name_en }}
                                </option>
                            @endforeach
                        </select>
                    </label>
                    <label>Target language (optional)
                        <select name="target_language" data-target-language>
                            <option value="">All languages</option>
                            <option value="ar">Arabic (AR)</option>
                            <option value="en">English (EN)</option>
                        </select>
                    </label>
                    <label>Engagement segment
                        <select name="target_segment" data-target-segment>
                            <option value="all">All users</option>
                            <option value="active">Active (≤ 7d)</option>
                            <option value="cooling">Cooling (8–30d)</option>
                            <option value="dormant">Dormant (&gt; 30d)</option>
                        </select>
                    </label>
                </div>

                <div class="grid grid-3">
                    <label>Deep-link target
                        <select name="deep_link_type">
                            <option value="jobs">Jobs tab (pre-filtered by city)</option>
                            <option value="improve_cv">Improve / Create CV</option>
                            <option value="ats_scan">ATS CV Scan</option>
                            <option value="home">Home</option>
                            <option value="notifications">Notifications inbox</option>
                        </select>
                    </label>
                    <label>Category (type)<input name="type" maxlength="60" placeholder="info" value="info"></label>
                    <label style="display:flex; align-items:center; gap:8px; margin-top:22px;">
                        <input type="checkbox" name="urgent_bypass_quiet_hours" value="1" style="width:auto;">
                        <span>Urgent (bypass quiet hours &amp; daily cap)</span>
                    </label>
                </div>

                <div class="grid grid-2">
                    <label>Audience
                        <select name="audience" required data-audience-select>
                            <option value="all">All users with an active device</option>
                            <option value="emails">Specific users (by email)</option>
                        </select>
                    </label>
                    <label>On tap
                        <select name="action_type" data-action-type-select>
                            <option value="notifications">Open notifications screen</option>
                            <option value="screen">Open an in-app screen</option>
                            <option value="url">Open a web link</option>
                        </select>
                    </label>
                </div>

                <label data-audience-emails style="display:none;">Recipient emails
                    <textarea name="emails" placeholder="Separate with commas, spaces, or new lines&#10;user1@example.com, user2@example.com"></textarea>
                </label>

                <div class="grid grid-2">
                    <label>Job title filter (optional)
                        <select name="job_title_ids[]" multiple size="8" data-job-title-ids style="min-height:140px;">
                            @foreach ($jobTitles as $title)
                                <option value="{{ $title->id }}">
                                    {{ $title->name_ar }} · {{ $title->name_en }} ({{ $title->category }})
                                </option>
                            @endforeach
                        </select>
                        <small class="muted">Hold Ctrl/Cmd to multi-select. Leave empty for all titles.</small>
                    </label>
                    <label>Category filter (optional)
                        <select name="job_title_category" data-job-title-category>
                            <option value="">Any category</option>
                            @foreach ($jobTitleCategories as $category)
                                <option value="{{ $category }}">{{ $category }}</option>
                            @endforeach
                        </select>
                        <small class="muted">Broad campaigns — uses the user’s declared job title category.</small>
                    </label>
                </div>

                <label data-action-url-field style="display:none;">Deep link / URL
                    <input name="action_url" maxlength="255" placeholder="analysis/15" data-action-url-input>
                    <small class="muted" data-action-url-hint>Screen route like <code>analysis/15</code>.</small>
                </label>

                <p class="muted" data-recipient-preview aria-live="polite" aria-atomic="true" style="margin:4px 0 0;">Estimated recipients: <strong data-recipient-count>—</strong></p>

                <div class="filter-actions">
                    <button class="button" type="submit" name="mode" value="send" data-loading-button data-confirm="Send this push notification to all matching users?"><span data-loading-label>Queue notification</span></button>
                    <button class="button button-secondary" type="submit" name="mode" value="test">Send test to me</button>
                    <button class="button button-secondary" type="button" data-close-dialog>Cancel</button>
                </div>
            </form>
    </x-admin.dialog>

    @if ($stalledCampaigns->isNotEmpty())
        <section class="card" style="margin-bottom:16px; border-color: rgba(250,204,21,.55);">
            <h3 style="margin:0 0 6px;">⚠️ Queue may not be running</h3>
            <p class="muted" style="margin:0 0 8px;">
                {{ $stalledCampaigns->count() }} campaign(s) have been queued for over {{ $stalledAfterMinutes }} minutes without a single delivery.
                Push notifications are processed by a background worker — start it so queued sends go out:
            </p>
            <pre style="margin:0 0 8px; padding:10px 12px; background:rgba(0,0,0,.06); border-radius:8px; overflow-x:auto;"><code>php artisan queue:work</code></pre>
            <ul style="margin:0; padding-left:18px;">
                @foreach ($stalledCampaigns as $stalled)
                    <li>“{{ $stalled->title }}” — queued {{ $stalled->created_at->diffForHumans() }}</li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="card" style="margin-bottom:16px;">
        <div class="grid grid-3">
            <div><span class="admin-eyebrow">Reachable users</span><h2 style="margin:4px 0 0;">{{ number_format($notificationStats['reachable_users']) }}</h2><p class="muted">have at least one active device token</p></div>
            <div><span class="admin-eyebrow">Active tokens</span><h2 style="margin:4px 0 0;">{{ number_format($notificationStats['active_tokens']) }}</h2><p class="muted">registered devices</p></div>
            <div><span class="admin-eyebrow">Notifications stored</span><h2 style="margin:4px 0 0;">{{ number_format($notificationStats['sent_total']) }}</h2><p class="muted">in-app records, all time</p></div>
        </div>
    </section>

    <section class="card">
        <div class="admin-section-header">
            <div>
                <h2>Campaigns</h2>
                <p class="muted">{{ $campaigns->total() }} campaigns · delivery updates as the queue processes.</p>
            </div>
        </div>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Title</th><th>Audience</th><th>Sent</th><th>Skipped</th><th>Opened</th><th>Status</th><th>Sent by</th><th>When</th></tr></thead>
                <tbody>
                    @forelse ($campaigns as $campaign)
                        <tr>
                            <td>{{ $campaign->title }}</td>
                            <td>
                                {{ ucfirst($campaign->audience) }}
                                @if ($campaign->target_language)
                                    · {{ strtoupper($campaign->target_language) }}
                                @endif
                            </td>
                            <td>{{ number_format($campaign->sent_count ?: $campaign->delivered) }}</td>
                            <td>{{ number_format($campaign->skipped_count) }}</td>
                            <td>{{ number_format($campaign->opened_count) }}</td>
                            <td>
                                @if (in_array($campaign->status, ['completed', 'sent'], true))
                                    <span class="badge badge-success">{{ ucfirst($campaign->status) }}</span>
                                @elseif ($stalledCampaigns->contains('id', $campaign->id))
                                    <span class="badge" style="background:rgba(250,204,21,.2); color:#92400e;" title="No chunks processed yet — is the queue worker running?">Stalled</span>
                                @else
                                    <span class="badge">{{ ucfirst($campaign->status) }}…</span>
                                @endif
                            </td>
                            <td>{{ $campaign->sent_by ?? '—' }}</td>
                            <td>{{ ($campaign->sent_at ?? $campaign->created_at)->format('Y-m-d H:i') }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="8">No notifications have been sent yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="pagination-wrap">{{ $campaigns->links('admin.partials.pagination') }}</div>
    </section>

    @push('admin_scripts')
        @php($notificationsJs = public_path('js/admin-notifications.js'))
        <script defer src="{{ asset('js/admin-notifications.js') }}?v={{ file_exists($notificationsJs) ? filemtime($notificationsJs) : '1' }}"></script>
    @endpush
@endsection
