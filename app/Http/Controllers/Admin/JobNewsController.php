<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesAdmin;
use App\Http\Controllers\Concerns\EscapesLikeWildcards;
use App\Http\Controllers\Concerns\ReadsStringInput;
use App\Http\Controllers\Concerns\RendersAdminPartial;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BulkUpdateJobNewsRequest;
use App\Http\Requests\Admin\StoreJobNewsRequest;
use App\Jobs\EnrichJobNewsWithGeminiJob;
use App\Models\JobNews;
use App\Services\Admin\DashboardMetrics;
use App\Services\Jobs\GeminiJobEnricherService;
use App\Services\JobsGoogleSheetSyncService;
use App\Services\JobsImportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\StreamedResponse;

class JobNewsController extends Controller
{
    use AuthorizesAdmin;
    use EscapesLikeWildcards;
    use ReadsStringInput;
    use RendersAdminPartial;

    public function index(Request $request)
    {
        $this->authorizeAdmin($request);

        return view('admin.jobs', [
            'jobNewsItems' => $this->adminQuery($request)
                ->paginate(25, ['*'], 'jobs_page')
                ->withQueryString(),
            'jobNewsFilters' => $this->stringOnly($request, ['job_q', 'job_source', 'job_status', 'job_language']),
            'jobNewsSummary' => $this->summary(),
            'jobsSheetLastSync' => Cache::get('jobs_sheet_last_sync'),
        ]);
    }

    public function store(StoreJobNewsRequest $request)
    {
        $this->authorizeAdmin($request);

        $jobNews = JobNews::create($request->normalizedData() + [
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
                'stats' => $this->summary(),
            ], 201);
        }

        return redirect()->route('admin.jobs.index')->with('status', 'Job saved.');
    }

    public function update(StoreJobNewsRequest $request, JobNews $jobNews)
    {
        $this->authorizeAdmin($request);

        $jobNews->update($request->normalizedData());

        return redirect()->route('admin.jobs.index', $this->stringOnly($request, ['job_q', 'job_source', 'job_status', 'job_language', 'jobs_page']))
            ->with('status', 'Job updated.');
    }

    public function bulk(BulkUpdateJobNewsRequest $request)
    {
        $this->authorizeAdmin($request);

        $validated = $request->validated();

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

        return redirect()->route('admin.jobs.index', $this->stringOnly($request, ['job_q', 'job_source', 'job_status', 'job_language']))
            ->with('status', $message);
    }

    public function destroy(Request $request, JobNews $jobNews)
    {
        $this->authorizeAdmin($request);

        $jobNews->delete();

        return redirect()->route('admin.jobs.index')->with('status', 'Job deleted.');
    }

    public function import(Request $request, JobsImportService $importer)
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
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            report($e);

            return redirect()->route('admin.jobs.index')
                ->with('jobs_import_error', 'File import failed: '.$e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('admin.jobs.index')
                ->with('jobs_import_error', 'File import failed due to an unexpected server error.');
        }

        return redirect()->route('admin.jobs.index')
            ->with('status', $this->formatImportStatus('File import', $result))
            ->with('jobs_import_errors', $result['errors']);
    }

    public function syncFromSheet(Request $request, JobsGoogleSheetSyncService $sync)
    {
        $this->authorizeAdmin($request);

        try {
            $result = $sync->sync();
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            report($e);

            return redirect()->route('admin.jobs.index')
                ->with('jobs_import_error', 'Google Sheets sync failed: '.$e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('admin.jobs.index')
                ->with('jobs_import_error', 'Google Sheets sync failed due to an unexpected server error.');
        }

        return redirect()->route('admin.jobs.index')
            ->with('status', $this->formatImportStatus('Google Sheets sync', $result))
            ->with('jobs_import_errors', $result['errors']);
    }

    public function downloadTemplate(Request $request): StreamedResponse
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

    public function enrichWithGemini(Request $request)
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

    /**
     * Single-query aggregate for admin jobs status summary cards.
     *
     * @return array{total: int, active: int, expired: int, future: int, draft: int}
     */
    public function summary(): array
    {
        $today = today()->toDateString();

        $row = JobNews::query()
            ->selectRaw(
                'COUNT(*) as total, '.
                'SUM(CASE WHEN is_published = 1 AND (valid_from IS NULL OR DATE(valid_from) <= ?) AND (valid_until IS NULL OR DATE(valid_until) >= ?) THEN 1 ELSE 0 END) as active, '.
                'SUM(CASE WHEN valid_until IS NOT NULL AND DATE(valid_until) < ? THEN 1 ELSE 0 END) as expired, '.
                'SUM(CASE WHEN valid_from IS NOT NULL AND DATE(valid_from) > ? THEN 1 ELSE 0 END) as future, '.
                'SUM(CASE WHEN is_published = 0 THEN 1 ELSE 0 END) as draft',
                [$today, $today, $today, $today]
            )
            ->first();

        return [
            'total' => (int) ($row->total ?? 0),
            'active' => (int) ($row->active ?? 0),
            'expired' => (int) ($row->expired ?? 0),
            'future' => (int) ($row->future ?? 0),
            'draft' => (int) ($row->draft ?? 0),
        ];
    }

    private function adminQuery(Request $request)
    {
        return JobNews::query()
            ->when($this->hasStringInput($request, 'job_q'), fn ($query) => $this->whereAnyLike($query, ['title', 'company', 'location', 'source_row_key'], $this->stringInput($request, 'job_q')))
            ->when($this->hasStringInput($request, 'job_source'), fn ($query) => $query->where('source', $this->stringInput($request, 'job_source')))
            ->when($this->hasStringInput($request, 'job_language'), fn ($query) => $query->where('language', $this->stringInput($request, 'job_language')))
            ->when($this->hasStringInput($request, 'job_status'), function ($query) use ($request): void {
                $today = today();

                match ($this->stringInput($request, 'job_status')) {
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
}
