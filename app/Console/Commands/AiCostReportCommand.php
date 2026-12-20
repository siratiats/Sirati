<?php

namespace App\Console\Commands;

use App\Models\AiCallLog;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class AiCostReportCommand extends Command
{
    /**
     * Estimated USD per 1M tokens: [input, output, cached input]. Unknown or
     * legacy (null provider) rows are priced as OpenAI gpt-4.1-mini, the only
     * provider that existed before ai_call_logs.provider was recorded.
     */
    private const PROVIDER_RATES_PER_MTOK = [
        'openai' => [0.40, 1.60, 0.10],
        'anthropic' => [1.00, 5.00, 0.10],
        'gemini' => [0.30, 2.50, 0.03],
        'deepinfra' => [0.40, 0.40, 0.40],
    ];

    private const DEFAULT_PROVIDER = 'openai';

    protected $signature = 'ai:cost-report {--days=30 : Number of days to include}';

    protected $description = 'Print AI call cost and latency stats per operation';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $since = Carbon::now()->subDays($days);

        $logs = AiCallLog::query()
            ->where('created_at', '>=', $since)
            ->orderBy('created_at')
            ->get(['operation', 'provider', 'model', 'input_tokens', 'output_tokens', 'cached_tokens', 'duration_ms', 'was_response_cache_hit']);

        if ($logs->isEmpty()) {
            $this->info("No AI call logs in the last {$days} day(s).");

            return self::SUCCESS;
        }

        $rows = $logs
            ->groupBy('operation')
            ->map(function ($group, string $operation): array {
                $count = $group->count();
                $inputTokens = (int) $group->sum('input_tokens');
                $outputTokens = (int) $group->sum('output_tokens');
                $cachedTokens = (int) $group->sum('cached_tokens');
                $durations = $group->pluck('duration_ms')->map(fn ($ms) => (int) $ms)->all();
                $meanDuration = (int) round(array_sum($durations) / max(1, count($durations)));
                $p95Duration = $this->percentile($durations, 95);
                $responseCacheHits = $group->where('was_response_cache_hit', true)->count();
                $responseHitRate = $count > 0 ? ($responseCacheHits / $count) * 100 : 0.0;
                $promptCacheRate = $inputTokens > 0 ? ($cachedTokens / $inputTokens) * 100 : 0.0;
                [$spend, $promptCacheSaving] = $this->estimateGroupCost($group);

                return [
                    $operation,
                    $count,
                    number_format($inputTokens),
                    number_format($outputTokens),
                    number_format($cachedTokens),
                    number_format($promptCacheRate, 1).'%',
                    '$'.number_format($promptCacheSaving, 4),
                    number_format($meanDuration).' ms',
                    number_format($p95Duration).' ms',
                    number_format($responseHitRate, 1).'%',
                    '$'.number_format($spend, 4),
                ];
            })
            ->sortKeys()
            ->values()
            ->all();

        $this->info("AI cost report — last {$days} day(s)");
        $this->newLine();
        $this->table(
            [
                'Operation',
                'Calls',
                'Input tokens',
                'Output tokens',
                'Cached tokens',
                'Prompt cache rate',
                'Prompt cache saving',
                'Mean duration',
                'p95 duration',
                'Response cache hit',
                'Est. spend',
            ],
            $rows,
        );

        $totalInput = (int) $logs->sum('input_tokens');
        $totalOutput = (int) $logs->sum('output_tokens');
        $totalCached = (int) $logs->sum('cached_tokens');
        // Same per-provider pricing as the rows, so Totals always equals the sum of the row spends.
        [$totalSpend, $totalPromptCacheSaving] = $this->estimateGroupCost($logs);
        $totalPromptCacheRate = $totalInput > 0 ? ($totalCached / $totalInput) * 100 : 0.0;

        $this->newLine();
        $this->line(sprintf(
            'Totals: calls=%d input=%s output=%s cached=%s prompt_cache_rate=%s%% prompt_cache_saving=$%s est. spend=$%s',
            $logs->count(),
            number_format($totalInput),
            number_format($totalOutput),
            number_format($totalCached),
            number_format($totalPromptCacheRate, 1),
            number_format($totalPromptCacheSaving, 4),
            number_format($totalSpend, 4),
        ));
        $this->comment(
            'Prompt cache rate = cached_tokens / input_tokens (OpenAI automatic prefix cache). '
            .'Saving = cached_tokens × ($0.40 − $0.10) / 1MTok. '
            .'If cached tokens stay 0 all day, the static prefix is not engaging — check length ≥1024 and no per-request system-prompt leakage.'
        );

        return self::SUCCESS;
    }

    /**
     * Price each provider's rows at that provider's rates and sum them.
     * input_tokens is total prompt tokens for every provider (it includes
     * cached_tokens), so non-cached input is input - cached.
     *
     * @param  \Illuminate\Support\Collection<int, AiCallLog>  $group
     * @return array{0: float, 1: float} [estimated spend, prompt-cache saving]
     */
    private function estimateGroupCost($group): array
    {
        $spend = 0.0;
        $saving = 0.0;

        foreach ($group->groupBy(fn ($log) => $this->rateKey($log->provider)) as $provider => $rows) {
            [$inputRate, $outputRate, $cachedRate] = self::PROVIDER_RATES_PER_MTOK[$provider];
            $input = (int) $rows->sum('input_tokens');
            $output = (int) $rows->sum('output_tokens');
            $cached = min((int) $rows->sum('cached_tokens'), $input);

            $spend += (($input - $cached) / 1_000_000) * $inputRate
                + ($cached / 1_000_000) * $cachedRate
                + ($output / 1_000_000) * $outputRate;
            $saving += ($cached / 1_000_000) * ($inputRate - $cachedRate);
        }

        return [$spend, $saving];
    }

    private function rateKey(?string $provider): string
    {
        $key = strtolower(trim((string) $provider));

        return isset(self::PROVIDER_RATES_PER_MTOK[$key]) ? $key : self::DEFAULT_PROVIDER;
    }

    /**
     * @param  list<int>  $values
     */
    private function percentile(array $values, float $percentile): int
    {
        if ($values === []) {
            return 0;
        }

        sort($values);
        $rank = (int) ceil(($percentile / 100) * count($values)) - 1;
        $index = max(0, min($rank, count($values) - 1));

        return (int) $values[$index];
    }
}
