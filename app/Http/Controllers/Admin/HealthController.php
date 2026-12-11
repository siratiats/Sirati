<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesAdmin;
use App\Http\Controllers\Controller;
use App\Services\Admin\DashboardMetrics;
use App\Services\Admin\QueueInspector;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class HealthController extends Controller
{
    use AuthorizesAdmin;

    public function index(Request $request, QueueInspector $queue, DashboardMetrics $metrics)
    {
        $this->authorizeAdmin($request);

        $since = now()->subDay();
        $now = now();

        return view('admin.health', [
            'database' => $this->databaseStatus(),
            'queue' => $queue->summary(),
            'failedJobs' => $queue->failedJobs(50),
            'pdfFailures' => $metrics->attempt(fn () => $queue->failedJobs(100, 'RenderCvPdfJob', $since), null),
            'ai' => $metrics->attempt(fn () => $metrics->aiUsage($since, $now), ['available' => false]),
            'recentErrors' => $metrics->attempt(fn () => $metrics->recentFailures(15), null),
            'checkedAt' => $now,
        ]);
    }

    public function retry(Request $request, string $id): RedirectResponse
    {
        $this->authorizeAdmin($request);

        if (! $this->isValidFailedJobId($id)) {
            abort(404);
        }

        if ($this->failedJobMissing($id)) {
            return redirect()->route('admin.health.index')->with('error', "Failed job {$id} was not found.");
        }

        return $this->runQueueCommand('queue:retry', ['id' => [$id]], "Failed job {$id} was pushed back onto its queue.");
    }

    public function forget(Request $request, string $id): RedirectResponse
    {
        $this->authorizeAdmin($request);

        if (! $this->isValidFailedJobId($id)) {
            abort(404);
        }

        if ($this->failedJobMissing($id)) {
            return redirect()->route('admin.health.index')->with('error', "Failed job {$id} was not found.");
        }

        return $this->runQueueCommand('queue:forget', ['id' => $id], "Failed job {$id} was deleted.");
    }

    private function isValidFailedJobId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9-]+$/', $id) === 1;
    }

    private function failedConnection(): ?string
    {
        $connection = config('queue.failed.database');

        return is_string($connection) && $connection !== '' ? $connection : null;
    }

    private function failedJobMissing(string $id): bool
    {
        $driver = (string) config('queue.failed.driver', 'database-uuids');
        if (! in_array($driver, ['database', 'database-uuids'], true)) {
            return false;
        }

        $connection = $this->failedConnection();
        $schema = DB::connection($connection)->getSchemaBuilder();
        $table = (string) config('queue.failed.table', 'failed_jobs');
        if (! $schema->hasTable($table)) {
            return true;
        }

        $hasUuid = $schema->hasColumn($table, 'uuid');
        if (! ctype_digit($id) && ! $hasUuid) {
            return true;
        }

        return ! DB::connection($connection)->table($table)
            ->where(function ($query) use ($id, $hasUuid): void {
                if (ctype_digit($id)) {
                    $query->where('id', (int) $id);
                    if ($hasUuid) {
                        $query->orWhere('uuid', $id);
                    }
                } else {
                    $query->where('uuid', $id);
                }
            })
            ->exists();
    }

    public function retryAll(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        return $this->runQueueCommand('queue:retry', ['id' => ['all']], 'All failed jobs were pushed back onto their queues.');
    }

    private function runQueueCommand(string $command, array $arguments, string $success): RedirectResponse
    {
        try {
            $exitCode = Artisan::call($command, $arguments);
        } catch (Throwable $exception) {
            report($exception);

            return redirect()->route('admin.health.index')->with('error', 'The queue command failed: '.class_basename($exception));
        }

        $output = trim(Artisan::output());
        $lower = strtolower($output);

        if (str_contains($lower, 'no retryable jobs')) {
            return redirect()->route('admin.health.index')->with('status', 'There are no failed jobs to retry.');
        }

        if ($exitCode !== 0 || str_contains($lower, 'no failed job') || str_contains($lower, 'unable to find')) {
            return redirect()->route('admin.health.index')->with('error', $output !== '' ? QueueInspector::firstLine($output) : 'The queue command failed.');
        }

        foreach (['today', '7d', '30d'] as $range) {
            Cache::forget(DashboardMetrics::cacheKey($range));
        }

        return redirect()->route('admin.health.index')->with('status', $success);
    }

    /**
     * @return array{ok: bool, latency_ms: ?float, driver: ?string}
     */
    private function databaseStatus(): array
    {
        try {
            $started = hrtime(true);
            DB::connection()->select('select 1');

            return [
                'ok' => true,
                'latency_ms' => round((hrtime(true) - $started) / 1_000_000, 1),
                'driver' => DB::connection()->getDriverName(),
            ];
        } catch (Throwable $exception) {
            report($exception);

            return ['ok' => false, 'latency_ms' => null, 'driver' => null];
        }
    }
}
