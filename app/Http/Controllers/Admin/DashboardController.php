<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesAdmin;
use App\Http\Controllers\Controller;
use App\Services\Admin\DashboardMetrics;
use App\Services\Admin\DashboardOverviewPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class DashboardController extends Controller
{
    use AuthorizesAdmin;

    public function index(Request $request, DashboardMetrics $metrics, DashboardOverviewPresenter $presenter)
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
        $boundFrom = $overview['window']['from'];
        $boundTo = $overview['window']['to'];

        return view('admin.index', [
            'range' => $range,
            'from' => $boundFrom,
            'to' => $boundTo,
            'metrics' => $overview,
            'presentation' => $presenter->present($overview, $range, $boundFrom, $boundTo),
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
}
