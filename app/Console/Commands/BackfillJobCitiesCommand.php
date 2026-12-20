<?php

namespace App\Console\Commands;

use App\Models\JobNews;
use App\Services\Cities\CityResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class BackfillJobCitiesCommand extends Command
{
    protected $signature = 'cities:backfill-jobs
        {--chunk=200 : Number of JobNews rows to process per chunk}
        {--force : Re-resolve rows that already have city_slugs populated}
        {--dry-run : Preview without saving changes}';

    protected $description = 'Backfill normalized city_raw and city_slugs on job_news rows using CityResolver.';

    public function handle(CityResolver $resolver): int
    {
        $chunkSize = max(1, (int) $this->option('chunk'));
        $force = (bool) $this->option('force');
        $dryRun = (bool) $this->option('dry-run');

        $query = JobNews::query()->orderBy('id');
        if (! $force) {
            $query->whereNull('city_slugs');
        }

        $scanned = 0;
        $updated = 0;
        $resolvedCount = 0;

        $query->chunkById($chunkSize, function ($jobs) use ($resolver, $dryRun, &$scanned, &$updated, &$resolvedCount): void {
            foreach ($jobs as $job) {
                $scanned++;

                $cityRaw = trim((string) $job->city_raw);
                $location = trim((string) $job->location);
                $city = trim((string) $job->city);

                // Prefer non-blank location over lossy legacy single-value city (including
                // when an earlier run copied legacy city into city_raw).
                $raw = ($cityRaw !== '' && $cityRaw !== $city)
                    ? $cityRaw
                    : ($location !== '' ? $location : ($city !== '' ? $city : $cityRaw));

                $slugs = $raw !== '' ? $resolver->resolve($raw, ! $dryRun) : [];

                if ($city !== '' && $city !== $raw) {
                    $citySlugs = $resolver->resolve($city, false);
                    if ($citySlugs !== []) {
                        $slugs = array_merge($slugs, $citySlugs);
                    }
                }

                if ($job->is_remote && ! in_array('remote', $slugs, true)) {
                    $slugs[] = 'remote';
                }

                $slugs = array_values(array_unique($slugs));
                if ($slugs !== []) {
                    $resolvedCount++;
                }

                $newCityRaw = $raw !== '' ? Str::limit($raw, 255, '') : $job->city_raw;

                if ($job->city_slugs === $slugs && $job->city_raw === $newCityRaw) {
                    continue;
                }

                $updated++;
                if (! $dryRun) {
                    $job->forceFill([
                        'city_raw' => $newCityRaw,
                        'city_slugs' => $slugs,
                    ])->saveQuietly();
                }
            }
        });

        $this->info(sprintf(
            'Scanned %d job(s): %d updated, %d resolved%s.',
            $scanned,
            $updated,
            $resolvedCount,
            $dryRun ? ' (dry-run)' : '',
        ));

        return self::SUCCESS;
    }
}
