<?php

namespace App\Services\Admin;

use Illuminate\Support\Facades\Route;

/**
 * Presentation helpers and operational threshold rules for the Admin Overview screen.
 */
class DashboardOverviewPresenter
{
    /**
     * @return array{
     *     rangeLabels: array<string, string>,
     *     customLabel: string,
     *     rangeText: string,
     *     refreshParams: array<string, mixed>,
     *     liveMetricsUrl: ?string,
     *     secondaryKpiLinks: array<string, ?string>,
     *     secondaryOrder: list<string>,
     *     attentionAlerts: list<array{severity: string, message: string, href: ?string, action: string}>
     * }
     */
    public function present(array $metrics, string $range, string $from, string $to): array
    {
        $customLabel = $from === $to ? $from : ($from.' → '.$to);

        $rangeLabels = ['today' => 'Today', '7d' => '7d', '30d' => '30d', 'custom' => 'Custom'];
        $rangeText = [
            'today' => 'today',
            '7d' => 'the last 7 days',
            '30d' => 'the last 30 days',
            'custom' => $customLabel,
        ][$range] ?? $customLabel;

        $refreshParams = $range === 'custom'
            ? ['range' => 'custom', 'from' => $from, 'to' => $to, 'refresh' => 1]
            : ['range' => $range, 'refresh' => 1];

        $liveMetricsUrl = Route::has('admin.metrics.json')
            ? route('admin.metrics.json', $range === 'custom' ? ['range' => 'custom', 'from' => $from, 'to' => $to] : ['range' => $range])
            : null;

        $secondaryKpiLinks = [
            'new_users' => Route::has('admin.users.index') ? route('admin.users.index') : null,
            'cv_analyses' => Route::has('admin.analyses.index') ? route('admin.analyses.index') : null,
            'generated_cvs' => Route::has('admin.generated-cvs.index') ? route('admin.generated-cvs.index') : null,
            'job_matches' => null,
            'premium_users' => Route::has('admin.users.index') ? route('admin.users.index', ['premium' => 'yes']) : null,
        ];

        return [
            'rangeLabels' => $rangeLabels,
            'customLabel' => $customLabel,
            'rangeText' => $rangeText,
            'refreshParams' => $refreshParams,
            'liveMetricsUrl' => $liveMetricsUrl,
            'secondaryKpiLinks' => $secondaryKpiLinks,
            'secondaryOrder' => ['new_users', 'cv_analyses', 'generated_cvs', 'job_matches', 'premium_users'],
            'attentionAlerts' => $this->buildAttentionAlerts($metrics),
        ];
    }

    public static function sparkColor(?float $delta): string
    {
        if ($delta !== null && $delta > 0) {
            return 'var(--ok-fill)';
        }
        if ($delta !== null && $delta < 0) {
            return 'var(--danger-fill)';
        }

        return 'var(--teal)';
    }

    /**
     * @return list<array{severity: string, message: string, href: ?string, action: string}>
     */
    private function buildAttentionAlerts(array $metrics): array
    {
        $alerts = [];
        $queue = $metrics['queue'] ?? [];
        $jobsPipeline = $metrics['jobs_pipeline'] ?? [];
        $pipeline = $metrics['pipeline'] ?? [];

        if (($queue['failed'] ?? 0) > 0) {
            $failedCount = (int) $queue['failed'];
            $alerts[] = [
                'severity' => 'danger',
                'message' => "{$failedCount} failed queue job(s) need attention",
                'href' => Route::has('admin.health.index') ? route('admin.health.index') : null,
                'action' => 'Inspect health',
            ];
        }

        if (
            ($jobsPipeline['available'] ?? false)
            && ($jobsPipeline['daily_budget_limit'] ?? 0) > 0
            && (($jobsPipeline['daily_budget_used'] ?? 0) / $jobsPipeline['daily_budget_limit']) >= 0.9
        ) {
            $budgetPctAlert = (int) round((($jobsPipeline['daily_budget_used'] ?? 0) / $jobsPipeline['daily_budget_limit']) * 100);
            $alerts[] = [
                'severity' => 'warning',
                'message' => "Daily Gemini jobs budget at {$budgetPctAlert}%",
                'href' => Route::has('admin.jobs.index') ? route('admin.jobs.index') : null,
                'action' => 'Review jobs',
            ];
        }

        if (($pipeline['available'] ?? false) && ($pipeline['failure_rate'] ?? 0) > 5) {
            $pipelineFailureRate = number_format((float) $pipeline['failure_rate'], 1);
            $alerts[] = [
                'severity' => 'warning',
                'message' => "CV pipeline failure rate is {$pipelineFailureRate}%",
                'href' => Route::has('admin.health.index') ? route('admin.health.index') : null,
                'action' => 'Check pipeline',
            ];
        }

        return $alerts;
    }
}
