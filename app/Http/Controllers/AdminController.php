<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AuthorizesAdmin;
use App\Jobs\EnrichJobNewsWithGeminiJob;
use App\Jobs\SendBulkNotificationJob;
use App\Models\CvAnalysis;
use App\Models\CvTemplate;
use App\Models\EducationContent;
use App\Models\EducationWaitlistEntry;
use App\Models\GeneratedCv;
use App\Models\JobNews;
use App\Models\JobTitle;
use App\Models\LandingLead;
use App\Models\MobileNotification;
use App\Models\NotificationCampaign;
use App\Models\SubscriptionAuditLog;
use App\Models\User;
use App\Models\UserFcmToken;
use App\Services\Admin\DashboardMetrics;
use App\Services\AtsScoringService;
use App\Services\Jobs\GeminiJobEnricherService;
use App\Services\JobsGoogleSheetSyncService;
use App\Services\JobsImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class AdminController extends Controller
{
    use AuthorizesAdmin;

    public function index(Request $request, DashboardMetrics $metrics)
    {
        $this->authorizeAdmin($request);

        $rawRange = $request->query('range');
        $rawFrom = $request->query('from');
        $rawTo = $request->query('to');
        $range = DashboardMetrics::normalizeRange(is_string($rawRange) ? $rawRange : null);
        $from = DashboardMetrics::normalizeDate(is_string($rawFrom) ? $rawFrom : null);
        $to = DashboardMetrics::normalizeDate(is_string($rawTo) ? $rawTo : null);

        if ($request->boolean('refresh')) {
            Cache::forget(DashboardMetrics::cacheKey($range, $from, $to));
        }

        $overview = $metrics->overview($range, $from, $to);

        return view('admin.index', [
            'range' => $range,
            'from' => $overview['window']['from'],
            'to' => $overview['window']['to'],
            'metrics' => $overview,
        ]);
    }

    public function metricsJson(Request $request, DashboardMetrics $metrics): JsonResponse
    {
        $this->authorizeAdmin($request);

        $rawRange = $request->query('range');
        $rawFrom = $request->query('from');
        $rawTo = $request->query('to');
        $range = DashboardMetrics::normalizeRange(is_string($rawRange) ? $rawRange : null);
        $from = DashboardMetrics::normalizeDate(is_string($rawFrom) ? $rawFrom : null);
        $to = DashboardMetrics::normalizeDate(is_string($rawTo) ? $rawTo : null);

        if ($request->boolean('refresh')) {
            Cache::forget(DashboardMetrics::cacheKey($range, $from, $to));
        }

        $overview = $metrics->overview($range, $from, $to);

        return response()->json([
            'range' => $range,
            'generated_at' => $overview['generated_at']->toISOString(),
            'updated_ago' => $overview['generated_at']->locale('en')->diffForHumans(null, true, true),
            'metrics' => [
                'active_users' => $overview['kpis']['active_users']['value'] ?? null,
                'new_users' => $overview['kpis']['new_users']['value'] ?? null,
                'cv_analyses' => $overview['kpis']['cv_analyses']['value'] ?? null,
                'generated_cvs' => $overview['kpis']['generated_cvs']['value'] ?? null,
                'job_matches' => $overview['kpis']['job_matches']['value'] ?? null,
                'premium_users' => $overview['kpis']['premium_users']['value'] ?? null,
                'app_downloads' => $overview['app_downloads']['total'] ?? null,
                'site_visits' => $overview['site_visits']['total'] ?? null,
                'paid_users' => $overview['paid_vs_users']['paid_users'] ?? null,
                'paid_total_users' => $overview['paid_vs_users']['total_users'] ?? null,
                'paid_conversion_rate' => $overview['paid_vs_users']['conversion_rate'] ?? null,
                'education_waitlist' => $overview['education_waitlist']['in_range'] ?? null,
                'jobs_enriched_in_range' => $overview['jobs_pipeline']['gemini_enriched_in_range'] ?? null,
                'queue_pending' => $overview['queue']['pending'] ?? null,
                'queue_failed' => $overview['queue']['failed'] ?? null,
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function enrichJobsWithGemini(Request $request)
    {
        $this->authorizeAdmin($request);

        if (! Schema::hasColumn('job_news', 'ai_enriched_at')) {
            return redirect()->back()->with('error', 'Gemini enrichment schema is not ready yet.');
        }

        $enricher = app(GeminiJobEnricherService::class);
        if (! $enricher->isConfigured()) {
            return redirect()->back()->with('error', 'Gemini job enrichment is not configured.');
        }

        $batchCap = min(15, $enricher->remainingDailyBudget());
        if ($batchCap === 0) {
            return redirect()->back()->with('error', 'Gemini daily enrichment budget has been reached.');
        }

        // Stream newest-first up to 500 unenriched rows so clean ATS feeds
        // (which shouldEnrich() skips) cannot starve older messy/Telegram rows.
        $jobs = JobNews::query()
            ->where('is_published', true)
            ->whereNull('ai_enriched_at')
            ->latest('published_at')
            ->latest('id')
            ->limit(500)
            ->cursor();

        $count = 0;
        foreach ($jobs as $job) {
            if ($count >= $batchCap) {
                break;
            }
            if (! $enricher->shouldEnrich($job)) {
                continue;
            }
            // Fast-path dedup alongside ShouldBeUnique on the job itself.
            if (! Cache::add("gemini_jobs:queued:{$job->id}", 1, 300)) {
                continue;
            }
            EnrichJobNewsWithGeminiJob::dispatch($job->id);
            $count++;
        }

        foreach (['today', '7d', '30d'] as $range) {
            Cache::forget(DashboardMetrics::cacheKey($range));
        }

        return redirect()->back()->with('status', "Queued {$count} job(s) for Gemini enrichment.");
    }

    public function educationWaitlist(Request $request)
    {
        $this->authorizeAdmin($request);

        $filters = $this->educationWaitlistFilters($request);

        $query = $this->educationWaitlistQuery($filters);

        $entries = $query
            ->with('user:id,name,email')
            ->latest()
            ->latest('id')
            ->paginate(25)
            ->withQueryString();

        $platformTotals = EducationWaitlistEntry::query()
            ->selectRaw('platform, count(*) as aggregate')
            ->groupBy('platform')
            ->pluck('aggregate', 'platform');

        $topRegions = EducationWaitlistEntry::query()
            ->selectRaw('region, count(*) as total')
            ->whereNotNull('region')
            ->where('region', '!=', '')
            ->groupBy('region')
            ->orderByDesc('total')
            ->limit(6)
            ->get()
            ->each(function ($row): void {
                $row->total = (int) $row->total;
            });

        return view('admin.education-waitlist', [
            'entries' => $entries,
            'filters' => $filters,
            'topRegions' => $topRegions,
            'summary' => [
                'total' => (int) $platformTotals->sum(),
                'ios' => (int) ($platformTotals['ios'] ?? 0),
                'android' => (int) ($platformTotals['android'] ?? 0),
            ],
        ]);
    }

    public function exportEducationWaitlist(Request $request): StreamedResponse
    {
        $this->authorizeAdmin($request);

        $filters = $this->educationWaitlistFilters($request);

        $filename = 'education-waitlist-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($filters): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            // UTF-8 BOM so Excel renders Arabic names and regions properly.
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Name', 'Phone', 'Email', 'Region', 'Device OS', 'App Version', 'Requested At']);

            foreach ($this->educationWaitlistQuery($filters)->lazyByIdDesc(200) as $row) {
                fputcsv($out, [
                    $this->csvSafe((string) $row->name),
                    $this->csvSafe((string) ($row->phone ?? '')),
                    $this->csvSafe((string) $row->email),
                    $this->csvSafe((string) ($row->region ?? '')),
                    strtoupper((string) $row->platform),
                    $this->csvSafe((string) ($row->app_version ?? '')),
                    $row->created_at?->format('Y-m-d H:i:s') ?? '',
                ]);
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @return array{q: string, platform: string, from: string, to: string}
     */
    private function educationWaitlistFilters(Request $request): array
    {
        $rawQ = $request->query('q');
        $rawPlatform = $request->query('platform');
        $rawFrom = $request->query('from');
        $rawTo = $request->query('to');

        return [
            'q' => is_string($rawQ) ? trim($rawQ) : '',
            'platform' => is_string($rawPlatform) && in_array($rawPlatform, EducationWaitlistEntry::PLATFORMS, true)
                ? $rawPlatform
                : '',
            'from' => DashboardMetrics::normalizeDate(is_string($rawFrom) ? $rawFrom : null) ?? '',
            'to' => DashboardMetrics::normalizeDate(is_string($rawTo) ? $rawTo : null) ?? '',
        ];
    }

    /**
     * Neutralize spreadsheet formula triggers (=, +, -, @, tab, CR) on CSV export.
     */
    private function csvSafe(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }

    /**
     * @param  array{q: string, platform: string, from: string, to: string}  $filters
     */
    private function educationWaitlistQuery(array $filters)
    {
        $from = $filters['from'];
        $to = $filters['to'];
        if ($from !== '' && $to !== '' && $from > $to) {
            [$from, $to] = [$to, $from];
        }

        return EducationWaitlistEntry::query()
            ->when($filters['q'] !== '', function ($query) use ($filters): void {
                $term = '%'.$filters['q'].'%';
                $query->where(function ($sub) use ($term): void {
                    $sub->where('name', 'like', $term)
                        ->orWhere('email', 'like', $term)
                        ->orWhere('phone', 'like', $term)
                        ->orWhere('region', 'like', $term);
                });
            })
            ->when($filters['platform'] !== '', fn ($query) => $query->where('platform', $filters['platform']))
            ->when($from !== '', fn ($query) => $query->where('created_at', '>=', Carbon::createFromFormat('Y-m-d', $from)->startOfDay()))
            ->when($to !== '', fn ($query) => $query->where('created_at', '<=', Carbon::createFromFormat('Y-m-d', $to)->endOfDay()));
    }

    public function cvTemplates(Request $request)
    {
        $this->authorizeAdmin($request);

        return view('admin.cv-templates', [
            'cvTemplates' => $this->cvTemplateAdminQuery($request)
                ->ordered()
                ->paginate(12, ['*'], 'templates_page')
                ->withQueryString(),
            'cvTemplateRenderers' => array_keys(config('cv_templates.renderers', [])),
            'cvTemplateFilters' => $request->only(['template_q', 'template_status', 'template_direction', 'template_renderer']),
        ]);
    }

    public function education(Request $request)
    {
        $this->authorizeAdmin($request);

        return view('admin.education', [
            'educationContents' => $this->educationAdminQuery($request)
                ->orderBy('language')
                ->orderBy('sort_order')
                ->latest()
                ->paginate(25, ['*'], 'education_page')
                ->withQueryString(),
            'educationFilters' => $request->only(['education_q', 'education_language', 'education_type', 'education_published', 'education_featured']),
        ]);
    }

    public function jobs(Request $request)
    {
        $this->authorizeAdmin($request);

        $jobNewsQuery = $this->jobNewsAdminQuery($request);

        return view('admin.jobs', [
            'jobNewsItems' => $jobNewsQuery
                ->paginate(25, ['*'], 'jobs_page')
                ->withQueryString(),
            'jobNewsFilters' => $request->only(['job_q', 'job_source', 'job_status', 'job_language']),
            'jobNewsSummary' => $this->jobNewsSummary(),
            'jobsSheetLastSync' => Cache::get('jobs_sheet_last_sync'),
        ]);
    }

    public function leads(Request $request)
    {
        $this->authorizeAdmin($request);

        return view('admin.leads', [
            'leads' => LandingLead::latest()->paginate(20, ['*'], 'leads_page')->withQueryString(),
        ]);
    }

    public function analyses(Request $request)
    {
        $this->authorizeAdmin($request);

        return view('admin.analyses', [
            'analyses' => CvAnalysis::latest()->paginate(20, ['*'], 'analyses_page')->withQueryString(),
        ]);
    }

    public function generatedCvs(Request $request)
    {
        $this->authorizeAdmin($request);

        return view('admin.generated-cvs', [
            'generatedCvs' => GeneratedCv::latest()->paginate(20, ['*'], 'generated_page')->withQueryString(),
        ]);
    }

    /** Dispatch user IDs to bulk-send jobs in batches of this size. */
    private const NOTIFICATION_CHUNK = 500;

    /** A 'sending' campaign with no processed chunks after this long looks stalled. */
    private const CAMPAIGN_STALLED_MINUTES = 3;

    public function notifications(Request $request)
    {
        $this->authorizeAdmin($request);

        // Campaigns still 'sending' well past dispatch with no chunk processed
        // usually mean the queue worker isn't running — surface that to the admin.
        $stalledCampaigns = NotificationCampaign::where('status', 'sending')
            ->where('chunks_completed', 0)
            ->where('created_at', '<', now()->subMinutes(self::CAMPAIGN_STALLED_MINUTES))
            ->latest()
            ->get(['id', 'title', 'created_at']);

        return view('admin.notifications', [
            'campaigns' => NotificationCampaign::latest()
                ->paginate(15, ['*'], 'campaigns_page')
                ->withQueryString(),
            'stalledCampaigns' => $stalledCampaigns,
            'stalledAfterMinutes' => self::CAMPAIGN_STALLED_MINUTES,
            'jobTitles' => JobTitle::query()
                ->active()
                ->orderBy('sort_order')
                ->orderBy('name_ar')
                ->get(['id', 'slug', 'name_ar', 'name_en', 'category']),
            'jobTitleCategories' => array_keys(AtsScoringService::jobKeywords()),
            'notificationStats' => [
                'reachable_users' => User::whereHas('fcmTokens', fn ($q) => $q->where('is_active', true))->count(),
                'active_tokens' => UserFcmToken::where('is_active', true)->count(),
                'sent_total' => MobileNotification::count(),
            ],
        ]);
    }

    /** Live recipient-count preview for the compose form (#5). */
    public function notificationRecipientCount(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate($this->notificationAudienceRules());

        $count = $this->recipientQuery(
            audience: $validated['audience'],
            emails: $validated['emails'] ?? null,
            jobTitleIds: array_map('intval', $validated['job_title_ids'] ?? []),
            category: $validated['job_title_category'] ?? null,
        )->count();

        return response()->json(['count' => $count]);
    }

    public function sendNotification(Request $request)
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate(array_merge([
            'title' => ['required', 'string', 'max:180'],
            'body' => ['required', 'string', 'max:1000'],
            'type' => ['nullable', 'string', 'max:60'],
            'action_type' => ['nullable', 'in:screen,url,notifications'],
            'action_url' => ['nullable', 'required_if:action_type,screen', 'required_if:action_type,url', 'string', 'max:255'],
            'mode' => ['nullable', 'in:send,test'],
        ], $this->notificationAudienceRules()));

        $isTest = ($validated['mode'] ?? 'send') === 'test';

        // A test send targets only the signed-in admin's own device(s).
        $query = $isTest
            ? User::whereKey($request->user()->id)
                ->whereHas('fcmTokens', fn ($q) => $q->where('is_active', true))
            : $this->recipientQuery(
                audience: $validated['audience'],
                emails: $validated['emails'] ?? null,
                jobTitleIds: array_map('intval', $validated['job_title_ids'] ?? []),
                category: $validated['job_title_category'] ?? null,
            );

        $userIds = $query->pluck('id')->all();

        if ($userIds === []) {
            $reason = $isTest
                ? 'Your admin account has no active device — open the app and sign in first.'
                : 'No reachable users matched — nothing was queued.';

            return redirect()->route('admin.notifications.index')->with('status', $reason);
        }

        $campaign = NotificationCampaign::create([
            'title' => $validated['title'],
            'body' => $validated['body'],
            'type' => $validated['type'] ?: 'info',
            'action_type' => $validated['action_type'] ?? null,
            'action_url' => $validated['action_url'] ?: null,
            'audience' => $isTest ? 'test' : $validated['audience'],
            'sent_by' => $request->user()->email,
            'recipients_queued' => count($userIds),
            'chunks_total' => (int) ceil(count($userIds) / self::NOTIFICATION_CHUNK),
            'status' => 'sending',
        ]);

        foreach (array_chunk($userIds, self::NOTIFICATION_CHUNK) as $chunk) {
            SendBulkNotificationJob::dispatch(
                userIds: $chunk,
                title: $campaign->title,
                body: $campaign->body,
                type: $campaign->type,
                actionType: $campaign->action_type,
                actionUrl: $campaign->action_url,
                campaignId: $campaign->id,
            );
        }

        $message = $isTest
            ? 'Test notification queued to your device.'
            : "Notification queued for {$campaign->recipients_queued} recipient(s).";

        return redirect()->route('admin.notifications.index')->with('status', $message);
    }

    /**
     * @return array<string, mixed>
     */
    private function notificationAudienceRules(): array
    {
        $categories = array_keys(AtsScoringService::jobKeywords());

        return [
            'audience' => ['required', 'in:all,emails'],
            'emails' => ['nullable', 'string', 'max:5000'],
            'job_title_ids' => ['nullable', 'array'],
            'job_title_ids.*' => ['integer', 'exists:job_titles,id'],
            'job_title_category' => ['nullable', 'string', Rule::in($categories)],
        ];
    }

    /**
     * Build the recipient query shared by the send action and the count preview.
     * Only users with at least one active device token are ever included.
     *
     * @param  list<int>  $jobTitleIds
     */
    private function recipientQuery(
        string $audience,
        ?string $emails,
        array $jobTitleIds = [],
        ?string $category = null,
    ) {
        $query = User::whereHas('fcmTokens', fn ($q) => $q->where('is_active', true));

        if ($audience === 'emails') {
            $list = collect(preg_split('/[\s,;]+/', (string) $emails))
                ->map(fn ($email) => trim($email))
                ->filter()
                ->unique()
                ->values();

            // No emails supplied → match nobody rather than everybody.
            $query->whereIn('email', $list->isEmpty() ? [''] : $list->all());
        }

        $jobTitleIds = array_values(array_filter($jobTitleIds));
        if ($jobTitleIds !== []) {
            $query->whereIn('job_title_id', $jobTitleIds);
        }

        if (filled($category)) {
            $query->whereHas('jobTitle', fn ($q) => $q->where('category', $category));
        }

        return $query;
    }

    private function cvTemplateAdminQuery(Request $request)
    {
        return CvTemplate::query()
            ->when($request->filled('template_q'), fn ($query) => $query->where('name_en', 'like', '%'.$request->input('template_q').'%')->orWhere('name_ar', 'like', '%'.$request->input('template_q').'%')->orWhere('slug', 'like', '%'.$request->input('template_q').'%'))
            ->when($request->input('template_status') === 'active', fn ($query) => $query->where('is_active', true))
            ->when($request->input('template_status') === 'inactive', fn ($query) => $query->where('is_active', false))
            ->when($request->input('template_status') === 'default', fn ($query) => $query->where('is_default', true))
            ->when($request->filled('template_direction'), fn ($query) => $query->where('language_direction', $request->input('template_direction')))
            ->when($request->filled('template_renderer'), fn ($query) => $query->where('renderer_key', $request->input('template_renderer')));
    }

    private function educationAdminQuery(Request $request)
    {
        return EducationContent::query()
            ->when($request->filled('education_q'), fn ($query) => $query->where('title', 'like', '%'.$request->input('education_q').'%')->orWhere('body', 'like', '%'.$request->input('education_q').'%')->orWhere('target_role', 'like', '%'.$request->input('education_q').'%'))
            ->when($request->filled('education_language'), fn ($query) => $query->where('language', $request->input('education_language')))
            ->when($request->filled('education_type'), fn ($query) => $query->where('type', $request->input('education_type')))
            ->when($request->filled('education_published'), fn ($query) => $query->where('is_published', $request->input('education_published') === '1'))
            ->when($request->filled('education_featured'), fn ($query) => $query->where('is_featured', $request->input('education_featured') === '1'));
    }

    private function jobNewsAdminQuery(Request $request)
    {
        return JobNews::query()
            ->when($request->filled('job_q'), function ($query) use ($request): void {
                $term = '%'.str_replace(['%', '_'], ['\%', '\_'], (string) $request->input('job_q')).'%';

                $query->where(function ($query) use ($term): void {
                    $query->where('title', 'like', $term)
                        ->orWhere('company', 'like', $term)
                        ->orWhere('location', 'like', $term)
                        ->orWhere('source_row_key', 'like', $term);
                });
            })
            ->when($request->filled('job_source'), fn ($query) => $query->where('source', $request->input('job_source')))
            ->when($request->filled('job_language'), fn ($query) => $query->where('language', $request->input('job_language')))
            ->when($request->filled('job_status'), function ($query) use ($request): void {
                $today = today();

                match ($request->input('job_status')) {
                    'active' => $query
                        ->where('is_published', true)
                        ->where(fn ($query) => $query->whereNull('valid_from')->orWhereDate('valid_from', '<=', $today))
                        ->where(fn ($query) => $query->whereNull('valid_until')->orWhereDate('valid_until', '>=', $today)),
                    'expired' => $query->whereNotNull('valid_until')->whereDate('valid_until', '<', $today),
                    'future' => $query->whereNotNull('valid_from')->whereDate('valid_from', '>', $today),
                    'draft' => $query->where('is_published', false),
                    default => null,
                };
            })
            ->orderBy('language')
            ->orderBy('sort_order')
            ->latest('published_at')
            ->latest();
    }

    private function jobNewsSummary(): array
    {
        $today = today();

        return [
            'total' => JobNews::count(),
            'active' => JobNews::query()->active()->count(),
            'expired' => JobNews::query()->whereNotNull('valid_until')->whereDate('valid_until', '<', $today)->count(),
            'future' => JobNews::query()->whereNotNull('valid_from')->whereDate('valid_from', '>', $today)->count(),
            'draft' => JobNews::query()->where('is_published', false)->count(),
        ];
    }

    public function storeCvTemplate(Request $request)
    {
        $this->authorizeAdmin($request);

        $validated = $this->validatedCvTemplateData($request);
        $template = null;

        DB::transaction(function () use (&$template, $validated, $request): void {
            if ($validated['is_default']) {
                CvTemplate::query()->update(['is_default' => false]);
                $validated['is_active'] = true;
            }

            $template = CvTemplate::create($validated);
            $this->storeCvTemplatePreview($request, $template);
        });

        if ($request->expectsJson()) {
            $template->refresh();

            return response()->json([
                'message' => 'CV template saved.',
                'item' => $template,
                'row_html' => $this->renderAdminPartial('admin.partials.cv-template-row', [
                    'template' => $template,
                ]),
                'dialog_html' => $this->renderAdminPartial('admin.partials.cv-template-edit-dialog', [
                    'template' => $template,
                    'cvTemplateRenderers' => array_keys(config('cv_templates.renderers', [])),
                ]),
                'stats' => [
                    'templates_total' => CvTemplate::count(),
                ],
            ], 201);
        }

        return redirect()->route('admin.cv-templates.index')->with('status', 'CV template saved.');
    }

    public function updateCvTemplate(Request $request, CvTemplate $cvTemplate)
    {
        $this->authorizeAdmin($request);

        $validated = $this->validatedCvTemplateData($request, $cvTemplate);

        DB::transaction(function () use ($cvTemplate, $validated, $request): void {
            if ($validated['is_default']) {
                CvTemplate::query()->whereKeyNot($cvTemplate->id)->update(['is_default' => false]);
                $validated['is_active'] = true;
            }

            $cvTemplate->update($validated);
            $this->storeCvTemplatePreview($request, $cvTemplate);
        });

        return redirect()->route('admin.cv-templates.index')->with('status', 'CV template updated.');
    }

    public function setDefaultCvTemplate(Request $request, CvTemplate $cvTemplate)
    {
        $this->authorizeAdmin($request);

        DB::transaction(function () use ($cvTemplate): void {
            CvTemplate::query()->whereKeyNot($cvTemplate->id)->update(['is_default' => false]);
            $cvTemplate->forceFill([
                'is_active' => true,
                'is_default' => true,
            ])->save();
        });

        return redirect()->route('admin.cv-templates.index')->with('status', 'Default template set.');
    }

    public function destroyCvTemplate(Request $request, CvTemplate $cvTemplate)
    {
        $this->authorizeAdmin($request);

        if ($cvTemplate->is_default && CvTemplate::query()->active()->whereKeyNot($cvTemplate->id)->count() === 0) {
            return redirect()->route('admin.cv-templates.index')
                ->with('jobs_import_error', 'Cannot archive the only active default template.');
        }

        if ($cvTemplate->is_default) {
            $replacement = CvTemplate::query()->active()->whereKeyNot($cvTemplate->id)->ordered()->first();
            $replacement?->forceFill(['is_default' => true])->save();
        }

        $cvTemplate->delete();

        return redirect()->route('admin.cv-templates.index')->with('status', 'CV template archived.');
    }

    public function storeEducationContent(Request $request)
    {
        $this->authorizeAdmin($request);

        $content = EducationContent::create($request->validate([
            'language' => ['required', 'in:ar,en'],
            'type' => ['required', 'in:study,certificate,news'],
            'title' => ['required', 'string', 'max:180'],
            'body' => ['required', 'string', 'max:2000'],
            'duration_label' => ['nullable', 'string', 'max:80'],
            'target_role' => ['nullable', 'string', 'max:120'],
            'badge' => ['nullable', 'string', 'max:80'],
            'button_label' => ['nullable', 'string', 'max:80'],
            'icon' => ['nullable', 'string', 'max:40'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'is_featured' => ['nullable', 'boolean'],
            'is_published' => ['nullable', 'boolean'],
        ]) + [
            'sort_order' => 0,
            'is_featured' => false,
            'is_published' => false,
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Education content saved.',
                'item' => $content,
                'row_html' => $this->renderAdminPartial('admin.partials.education-row', [
                    'content' => $content,
                ]),
                'stats' => [
                    'education_total' => EducationContent::count(),
                ],
            ], 201);
        }

        return redirect()->route('admin.education.index')->with('status', 'Education content saved.');
    }

    public function destroyEducationContent(Request $request, EducationContent $educationContent)
    {
        $this->authorizeAdmin($request);

        $educationContent->delete();

        return redirect()->route('admin.education.index')->with('status', 'Education content deleted.');
    }

    public function storeJobNews(Request $request)
    {
        $this->authorizeAdmin($request);

        $jobNews = JobNews::create($this->validatedJobNewsData($request) + [
            'sort_order' => 0,
            'is_published' => false,
            'source' => JobsImportService::SOURCE_MANUAL,
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Job saved.',
                'item' => $jobNews,
                'row_html' => $this->renderAdminPartial('admin.partials.job-row', [
                    'item' => $jobNews,
                ]),
                'dialog_html' => $this->renderAdminPartial('admin.partials.job-edit-dialog', [
                    'item' => $jobNews,
                    'jobFilters' => [],
                    'jobNewsItems' => null,
                ]),
                'stats' => $this->jobNewsSummary(),
            ], 201);
        }

        return redirect()->route('admin.jobs.index')->with('status', 'Job saved.');
    }

    public function updateJobNews(Request $request, JobNews $jobNews)
    {
        $this->authorizeAdmin($request);

        $jobNews->update($this->validatedJobNewsData($request));

        return redirect()->route('admin.jobs.index', $request->only(['job_q', 'job_source', 'job_status', 'job_language', 'jobs_page']))
            ->with('status', 'Job updated.');
    }

    public function bulkUpdateJobNews(Request $request)
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'exists:job_news,id'],
            'action' => ['required', 'in:publish,unpublish,delete'],
        ]);

        $query = JobNews::query()->whereIn('id', $validated['ids']);
        $count = $query->count();

        match ($validated['action']) {
            'publish' => $query->update(['is_published' => true]),
            'unpublish' => $query->update(['is_published' => false]),
            'delete' => $query->delete(),
        };

        $message = match ($validated['action']) {
            'publish' => "{$count} jobs published.",
            'unpublish' => "{$count} jobs unpublished.",
            'delete' => "{$count} jobs deleted.",
        };

        return redirect()->route('admin.jobs.index', $request->only(['job_q', 'job_source', 'job_status', 'job_language']))
            ->with('status', $message);
    }

    public function destroyJobNews(Request $request, JobNews $jobNews)
    {
        $this->authorizeAdmin($request);

        $jobNews->delete();

        return redirect()->route('admin.jobs.index')->with('status', 'Job deleted.');
    }

    public function importJobsFromFile(Request $request, JobsImportService $importer)
    {
        $this->authorizeAdmin($request);

        $request->validate([
            'jobs_file' => ['required', 'file', 'max:5120', 'mimes:xlsx,xls,csv,txt,ods'],
        ]);

        try {
            $result = $importer->importUploadedFile(
                $request->file('jobs_file'),
                JobsImportService::SOURCE_UPLOAD,
            );
        } catch (\Throwable $e) {
            return redirect()->route('admin.jobs.index')
                ->with('jobs_import_error', 'File import failed: '.$e->getMessage());
        }

        return redirect()->route('admin.jobs.index')
            ->with('status', $this->formatImportStatus('File import', $result))
            ->with('jobs_import_errors', $result['errors']);
    }

    public function syncJobsFromGoogleSheet(Request $request, JobsGoogleSheetSyncService $sync)
    {
        $this->authorizeAdmin($request);

        try {
            $result = $sync->sync();
        } catch (\Throwable $e) {
            return redirect()->route('admin.jobs.index')
                ->with('jobs_import_error', 'Google Sheets sync failed: '.$e->getMessage());
        }

        return redirect()->route('admin.jobs.index')
            ->with('status', $this->formatImportStatus('Google Sheets sync', $result))
            ->with('jobs_import_errors', $result['errors']);
    }

    public function downloadJobsTemplate(Request $request): StreamedResponse
    {
        $this->authorizeAdmin($request);

        $rows = [
            ['job_id', 'language', 'title', 'company', 'location', 'body', 'url', 'apply_url', 'published_at', 'valid_from', 'valid_until', 'sort_order', 'is_published'],
            ['JOB-001', 'en', 'Flutter Developer', 'Hope Company', 'Riyadh', 'Build Flutter screens and integrate backend APIs.', 'https://example.com/jobs/JOB-001', 'https://example.com/apply/JOB-001', '2026-06-29', '2026-06-29', '2026-07-29', '0', '1'],
            ['JOB-002', 'en', 'Backend Engineer', 'Example Co.', 'Remote', 'Build and maintain Laravel services.', 'https://example.com/jobs/JOB-002', 'https://example.com/apply/JOB-002', '2026-06-29', '2026-06-29', '2026-07-29', '0', '1'],
        ];

        return response()->streamDownload(function () use ($rows): void {
            $handle = fopen('php://output', 'w');
            // UTF-8 BOM so Excel opens Arabic correctly
            fwrite($handle, "\xEF\xBB\xBF");
            foreach ($rows as $row) {
                fputcsv($handle, $row);
            }
            fclose($handle);
        }, 'jobs-template.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function renderAdminPartial(string $view, array $data = []): string
    {
        return trim(view($view, $data)->render());
    }

    private function formatImportStatus(string $action, array $result): string
    {
        return sprintf(
            '%s: %d created, %d updated, %d skipped, %d errors.',
            $action,
            $result['created'],
            $result['updated'],
            $result['skipped'],
            count($result['errors']),
        );
    }

    private function validatedCvTemplateData(Request $request, ?CvTemplate $template = null): array
    {
        $validated = $request->validate([
            'name_ar' => ['required', 'string', 'max:120'],
            'name_en' => ['required', 'string', 'max:120'],
            'slug' => ['nullable', 'alpha_dash', 'max:140', Rule::unique('cv_templates', 'slug')->ignore($template?->id)],
            'renderer_key' => ['required', Rule::in(array_keys(config('cv_templates.renderers', [])))],
            'preview_image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'language_direction' => ['required', 'in:rtl,ltr,both'],
            'supported_languages' => ['required', 'array', 'min:1'],
            'supported_languages.*' => ['in:ar,en'],
            'supported_sections' => ['nullable', 'array'],
            'supported_sections.*' => ['string', 'max:60'],
            'primary_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'accent_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'is_active' => ['nullable', 'boolean'],
            'is_default' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:10000'],
            // Layout style (config_json.style / section settings)
            'style' => ['nullable', 'array'],
            'style.text_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'style.muted_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'style.divider_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'style.font_size' => ['nullable', 'numeric', 'min:7', 'max:14'],
            'style.name_size' => ['nullable', 'numeric', 'min:12', 'max:36'],
            'style.section_title_size' => ['nullable', 'numeric', 'min:8', 'max:18'],
            'style.uppercase_name' => ['nullable', 'boolean'],
            'style.uppercase_section_titles' => ['nullable', 'boolean'],
            'section_order' => ['nullable', 'string', 'max:300'],
            'hidden_sections' => ['nullable', 'array'],
            'hidden_sections.*' => ['string', Rule::in(config('cv_templates.section_order', []))],
            'section_titles' => ['nullable', 'array'],
            'section_titles.*.ar' => ['nullable', 'string', 'max:80'],
            'section_titles.*.en' => ['nullable', 'string', 'max:80'],
        ]);

        $validated['slug'] = $validated['slug'] ?: Str::slug($validated['name_en'] ?: $validated['name_ar']);
        $validated['supported_sections'] = array_values($validated['supported_sections'] ?? []);
        $validated['color_tokens'] = array_filter([
            'primary' => $validated['primary_color'] ?? null,
            'accent' => $validated['accent_color'] ?? null,
        ]);
        $validated['config_json'] = $this->cvTemplateConfig($request, $validated, $template);
        $validated['is_active'] = (bool) ($validated['is_active'] ?? false);
        $validated['is_default'] = (bool) ($validated['is_default'] ?? false);
        $validated['sort_order'] = (int) ($validated['sort_order'] ?? 0);

        unset(
            $validated['preview_image'], $validated['primary_color'], $validated['accent_color'],
            $validated['style'], $validated['section_order'], $validated['hidden_sections'], $validated['section_titles'],
        );

        return $validated;
    }

    /**
     * Merge admin layout settings into config_json, keeping unrelated metadata.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function cvTemplateConfig(Request $request, array $validated, ?CvTemplate $template): array
    {
        $config = $template?->config_json ?: [];

        // Older forms without layout fields must not wipe saved settings.
        if (! $request->has('style_form')) {
            return $config;
        }

        $style = array_filter(
            (array) ($validated['style'] ?? []),
            fn (mixed $value): bool => $value !== null && $value !== '',
        );
        foreach (['uppercase_name', 'uppercase_section_titles'] as $flag) {
            $style[$flag] = (bool) ($validated['style'][$flag] ?? false);
        }
        foreach (['font_size', 'name_size', 'section_title_size'] as $size) {
            if (isset($style[$size])) {
                $style[$size] = (float) $style[$size];
            }
        }

        $known = config('cv_templates.section_order', []);
        $order = array_values(array_unique(array_filter(
            array_map('trim', explode(',', (string) ($validated['section_order'] ?? ''))),
            fn (string $key): bool => in_array($key, $known, true),
        )));

        $titles = [];
        foreach ((array) ($validated['section_titles'] ?? []) as $key => $labels) {
            if (! in_array($key, $known, true)) {
                continue;
            }
            $labels = array_filter(array_map(fn ($v) => trim((string) $v), (array) $labels));
            if ($labels !== []) {
                $titles[$key] = $labels;
            }
        }

        $config['style'] = $style;
        $config['section_order'] = $order;
        $config['hidden_sections'] = array_values($validated['hidden_sections'] ?? []);
        $config['section_titles'] = $titles;

        return $config;
    }

    private function storeCvTemplatePreview(Request $request, CvTemplate $template): void
    {
        if (! $request->hasFile('preview_image')) {
            return;
        }

        if ($template->preview_image_path) {
            Storage::disk('public')->delete($template->preview_image_path);
        }

        $path = $request->file('preview_image')->store('cv-template-previews/'.$template->slug, 'public');
        $template->forceFill(['preview_image_path' => $path])->save();
    }

    private function validatedJobNewsData(Request $request): array
    {
        return $request->validate([
            'language' => ['required', 'in:ar,en'],
            'title' => ['required', 'string', 'max:180'],
            'company' => ['nullable', 'string', 'max:160'],
            'location' => ['nullable', 'string', 'max:160'],
            'body' => ['required', 'string', 'max:3000'],
            'url' => ['nullable', 'url', 'max:255'],
            'apply_url' => ['nullable', 'url', 'max:500'],
            'published_at' => ['nullable', 'date'],
            'valid_from' => ['nullable', 'date'],
            'valid_until' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'is_published' => ['nullable', 'boolean'],
        ]) + [
            'sort_order' => 0,
            'is_published' => false,
        ];
    }

    public function grantUserPremium(Request $request, User $user)
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'plan_id' => ['nullable', 'string', 'max:100'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $days = (int) ($validated['days'] ?? 30);
        $previousUntil = $user->premium_until;
        $until = Carbon::now()->addDays($days);
        $planId = $validated['plan_id'] ?? 'admin_grant';
        $reason = $validated['reason'] ?? 'Granted manually via Admin panel';

        $user->grantSubscription(
            expiresAt: $until,
            planId: $planId,
            provider: 'admin',
            externalId: 'admin_'.($request->user()?->id ?? 'system').'_'.time(),
        );

        SubscriptionAuditLog::create([
            'user_id' => $user->id,
            'admin_id' => $request->user()?->id,
            'action' => 'grant',
            'reason' => $reason,
            'previous_premium_until' => $previousUntil,
            'new_premium_until' => $until,
            'metadata' => ['days' => $days, 'plan_id' => $planId],
        ]);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Premium granted for {$days} days.",
                'user' => [
                    'id' => $user->id,
                    'is_premium' => $user->isPremium(),
                    'premium_until' => $user->premium_until?->toIso8601String(),
                ],
            ]);
        }

        return back()->with('status', "Premium granted to user {$user->id} until {$until->toDateString()}.");
    }

    public function revokeUserPremium(Request $request, User $user)
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $previousUntil = $user->premium_until;
        $reason = $validated['reason'] ?? 'Revoked manually via Admin panel';

        $user->revokeSubscription();

        SubscriptionAuditLog::create([
            'user_id' => $user->id,
            'admin_id' => $request->user()?->id,
            'action' => 'revoke',
            'reason' => $reason,
            'previous_premium_until' => $previousUntil,
            'new_premium_until' => $user->premium_until,
            'metadata' => [],
        ]);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Premium revoked.',
                'user' => [
                    'id' => $user->id,
                    'is_premium' => $user->isPremium(),
                    'premium_until' => null,
                ],
            ]);
        }

        return back()->with('status', "Premium revoked for user {$user->id}.");
    }
}
