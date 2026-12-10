<?php

namespace App\Console\Commands;

use App\Models\City;
use App\Models\User;
use Illuminate\Console\Command;

class BackfillUserCitiesCommand extends Command
{
    protected $signature = 'users:backfill-cities
        {--dry-run : Preview matches without updating user records}
        {--overwrite : Re-resolve users that already have a city_code}';

    protected $description = 'Map existing free-text users.location values to canonical cities.code.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $overwrite = (bool) $this->option('overwrite');

        $cities = City::query()
            ->active()
            ->where('code', '!=', 'other')
            ->ordered()
            ->get();

        if ($cities->isEmpty()) {
            $this->warn('No active cities found. Run SaudiCitySeeder first.');

            return self::SUCCESS;
        }

        $query = User::query()
            ->whereNotNull('location')
            ->where('location', '!=', '');

        if (! $overwrite) {
            $query->whereNull('city_code');
        }

        $scanned = 0;
        $matched = 0;
        $unmatched = 0;

        $query->orderBy('id')->chunkById(500, function ($users) use ($cities, $dryRun, &$scanned, &$matched, &$unmatched): void {
            foreach ($users as $user) {
                $scanned++;
                $city = City::resolveFromFreeText($user->location, $cities);
                if ($city === null) {
                    $unmatched++;

                    continue;
                }

                $matched++;
                if (! $dryRun && $user->city_code !== $city->code) {
                    $user->forceFill(['city_code' => $city->code])->save();
                }
            }
        });

        $this->info(sprintf(
            'Scanned %d user(s): %d matched, %d unmatched%s.',
            $scanned,
            $matched,
            $unmatched,
            $dryRun ? ' (dry-run)' : '',
        ));

        return self::SUCCESS;
    }
}
