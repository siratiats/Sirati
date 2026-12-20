<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\City;
use Database\Seeders\SaudiCitySeeder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class CityController extends Controller
{
    public const CACHE_KEY = 'api.cities.active.v1';

    public function index(): JsonResponse
    {
        $cached = Cache::get(self::CACHE_KEY);
        // Entries cached before the metadata fields existed lack synonyms; rebuild them.
        if (is_array($cached) && ($cached === [] || array_key_exists('synonyms', $cached[0] ?? []))) {
            return response()->json(['data' => $cached]);
        }

        if (Schema::hasTable('cities')) {
            $cities = City::query()
                ->active()
                ->orderedByWeight()
                ->get(['slug', 'code', 'name_ar', 'name_en', 'region', 'region_slug', 'metro_slug', 'province_ar', 'province_en', 'synonyms', 'aliases', 'sort_weight']);

            if ($cities->isNotEmpty()) {
                $payload = $cities->map(static fn (City $city): array => [
                    'slug' => (string) ($city->slug ?: $city->code),
                    'name_ar' => (string) $city->name_ar,
                    'name_en' => (string) $city->name_en,
                    'region_slug' => (string) ($city->region_slug ?: $city->region),
                    'metro_slug' => $city->metro_slug,
                    'province_ar' => $city->province_ar,
                    'province_en' => $city->province_en,
                    'synonyms' => self::stringList($city->synonyms ?? $city->aliases),
                    'aliases' => self::stringList($city->aliases ?? $city->synonyms),
                    'sort_weight' => (int) ($city->sort_weight ?? 100),
                ])->values()->all();

                Cache::put(self::CACHE_KEY, $payload, now()->addHours(6));

                return response()->json(['data' => $payload]);
            }
        }

        // Graceful fallback when table is empty (e.g. unseeded test environments).
        $rows = SaudiCitySeeder::rows();
        usort($rows, static function (array $a, array $b): int {
            $weightDiff = ($b['sort_weight'] ?? 100) <=> ($a['sort_weight'] ?? 100);

            return $weightDiff !== 0 ? $weightDiff : strcmp((string) $a['name_en'], (string) $b['name_en']);
        });

        $fallback = array_map(static fn (array $row): array => [
            'slug' => (string) $row['slug'],
            'name_ar' => (string) $row['name_ar'],
            'name_en' => (string) $row['name_en'],
            'region_slug' => (string) $row['region_slug'],
            'metro_slug' => $row['metro_slug'],
            'province_ar' => $row['province_ar'] ?? null,
            'province_en' => $row['province_en'] ?? null,
            'synonyms' => self::stringList($row['synonyms'] ?? $row['aliases'] ?? []),
            'aliases' => self::stringList($row['aliases'] ?? $row['synonyms'] ?? []),
            'sort_weight' => (int) ($row['sort_weight'] ?? 100),
        ], $rows);

        return response()->json(['data' => $fallback]);
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn (mixed $v): string => trim((string) $v), $value),
            static fn (string $v): bool => $v !== '',
        ));
    }
}
