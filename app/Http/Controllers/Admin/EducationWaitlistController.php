<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesAdmin;
use App\Http\Controllers\Concerns\EscapesLikeWildcards;
use App\Http\Controllers\Controller;
use App\Models\EducationWaitlistEntry;
use App\Services\Admin\DashboardMetrics;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EducationWaitlistController extends Controller
{
    use AuthorizesAdmin;
    use EscapesLikeWildcards;

    public function index(Request $request)
    {
        $this->authorizeAdmin($request);

        $filters = $this->filters($request);

        $entries = $this->query($filters)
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

    public function export(Request $request): StreamedResponse
    {
        $this->authorizeAdmin($request);

        $filters = $this->filters($request);
        $filename = 'education-waitlist-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($filters): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            // UTF-8 BOM so Excel renders Arabic names and regions properly.
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Name', 'Phone', 'Email', 'Region', 'Device OS', 'App Version', 'Requested At']);

            foreach ($this->query($filters)->lazyByIdDesc(200) as $row) {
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
    private function filters(Request $request): array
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
    private function query(array $filters)
    {
        $from = $filters['from'];
        $to = $filters['to'];
        if ($from !== '' && $to !== '' && $from > $to) {
            [$from, $to] = [$to, $from];
        }

        return EducationWaitlistEntry::query()
            ->when($filters['q'] !== '', fn ($query) => $this->whereAnyLike($query, ['name', 'email', 'phone', 'region'], $filters['q']))
            ->when($filters['platform'] !== '', fn ($query) => $query->where('platform', $filters['platform']))
            ->when($from !== '', fn ($query) => $query->where('created_at', '>=', Carbon::createFromFormat('Y-m-d', $from)->startOfDay()))
            ->when($to !== '', fn ($query) => $query->where('created_at', '<=', Carbon::createFromFormat('Y-m-d', $to)->endOfDay()));
    }
}
