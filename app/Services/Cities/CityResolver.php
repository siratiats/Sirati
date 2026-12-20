<?php

namespace App\Services\Cities;

use App\Models\City;
use App\Models\UnmappedCity;
use Database\Seeders\SaudiCitySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class CityResolver
{
    public const CACHE_KEY = 'cities.resolver.map.v1';

    /**
     * In-memory memoized taxonomy payload:
     * - lookup: array<string, string> (normalized alias/name/slug => canonical slug)
     * - cities: array<string, array{slug: string, name_en: string, region_slug: ?string, metro_slug: ?string, sort_weight: int}>
     * - metros: array<string, list<string>> (metro_slug => ordered canonical slugs)
     * - regions: array<string, list<string>> (region_slug => ordered canonical slugs)
     *
     * @var array{
     *     lookup: array<string, string>,
     *     cities: array<string, array{slug: string, name_en: string, region_slug: ?string, metro_slug: ?string, sort_weight: int}>,
     *     metros: array<string, list<string>>,
     *     regions: array<string, list<string>>,
     * }|null
     */
    private ?array $taxonomy = null;

    /**
     * Normalize an Arabic or English city string into a canonical lookup key.
     *
     * Applies NFKC, strips Arabic tashkeel/tatweel, unifies hamza/alef forms
     * (أإآٱ -> ا), ة -> ه, ى -> ي, lowercases Latin, strips Saudi country
     * noise, collapses punctuation/whitespace, and drops leading Arabic `ال`.
     */
    public function normalize(string $value): string
    {
        $clean = trim($value);
        if ($clean === '') {
            return '';
        }

        if (class_exists(\Normalizer::class)) {
            $nfkc = \Normalizer::normalize($clean, \Normalizer::FORM_KC);
            if (is_string($nfkc)) {
                $clean = $nfkc;
            }
        }

        // Strip Arabic diacritics (tashkeel) and tatweel.
        $clean = preg_replace('/[\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}\x{0640}]/u', '', $clean) ?? $clean;

        // Unify alef/hamza forms, taa marbuta, and alef maksura.
        $clean = strtr($clean, [
            'أ' => 'ا',
            'إ' => 'ا',
            'آ' => 'ا',
            'ٱ' => 'ا',
            'ة' => 'ه',
            'ى' => 'ي',
        ]);

        // Lowercase Latin & Arabic case folding.
        $clean = mb_strtolower($clean, 'UTF-8');

        // Replace non-letter/non-digit characters with spaces and collapse whitespace
        // before stripping Saudi country noise so parenthesized/punctuated forms like
        // "Riyadh (Saudi Arabia)", "الرياض (السعودية)", and "Riyadh, Saudi Arabia."
        // normalize cleanly without polluting unmapped_cities.
        $clean = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $clean) ?? $clean;
        $clean = trim(preg_replace('/\s+/u', ' ', $clean) ?? $clean);

        if ($clean === '') {
            return '';
        }

        // Strip Saudi country suffixes/phrases.
        $clean = preg_replace(
            '/(?:^|\s)(?:kingdom\s+of\s+saudi\s+arabia|saudi\s+arabia|ksa|المملكه\s+العربيه\s+السعوديه|السعوديه)(?=$|\s)/u',
            ' ',
            $clean
        ) ?? $clean;
        $clean = trim(preg_replace('/\s+/u', ' ', $clean) ?? $clean);

        if ($clean === '') {
            return '';
        }

        // Drop leading Arabic definite article `ال` on words with >= 2 remaining Arabic letters.
        $clean = preg_replace('/(?:^|\s)\Kال(?=\p{Arabic}{2,})/u', '', $clean) ?? $clean;

        return trim(preg_replace('/\s+/u', ' ', $clean) ?? $clean);
    }

    /**
     * Resolve a raw city or multi-city string into unique canonical city slugs.
     *
     * @return array<int, string>
     */
    public function resolve(?string $raw, bool $recordUnmapped = true): array
    {
        $rawText = trim((string) $raw);
        if ($rawText === '') {
            return [];
        }

        $taxonomy = $this->loadTaxonomy();
        $lookup = $taxonomy['lookup'];

        // Fast path: whole input resolves directly (preserves hyphenated names like "Al-Khobar, Saudi Arabia").
        $wholeNormalized = $this->normalize($rawText);
        if ($wholeNormalized === '') {
            return [];
        }

        if (isset($lookup[$wholeNormalized])) {
            return [$lookup[$wholeNormalized]];
        }

        $resolved = [];
        $unmappedTokens = [];

        foreach ($this->splitTokens($rawText) as $token) {
            $normalized = $this->normalize($token);
            if ($normalized === '') {
                continue;
            }

            if (isset($lookup[$normalized])) {
                $resolved[] = $lookup[$normalized];

                continue;
            }

            // Second-pass split on hyphen if not already split (e.g. "Riyadh-Jeddah" without spaces).
            // Greedy longest-span match across hyphen segments so hyphenated names such as
            // "Riyadh-Dhahran-Al-Janoub" resolve as [riyadh, dhahran_aljanoub]; negations
            // ("Non-Remote", "not-Riyadh") never resolve to the negated place.
            if (str_contains($token, '-')) {
                $segments = array_values(array_filter(
                    array_map('trim', explode('-', $token)),
                    static fn (string $segment): bool => $segment !== '',
                ));

                if (count($segments) > 1) {
                    $subMatchedAny = false;
                    $subUnmapped = [];
                    $count = count($segments);
                    $i = 0;

                    while ($i < $count) {
                        if (in_array(mb_strtolower($segments[$i], 'UTF-8'), ['non', 'not', 'no'], true)) {
                            // Negation prefix: drop it together with the segment it negates.
                            $i += 2;

                            continue;
                        }

                        $matched = false;
                        for ($j = $count; $j > $i; $j--) {
                            $span = implode('-', array_slice($segments, $i, $j - $i));
                            $spanNorm = $this->normalize($span);
                            if ($spanNorm !== '' && isset($lookup[$spanNorm])) {
                                $resolved[] = $lookup[$spanNorm];
                                $subMatchedAny = true;
                                $i = $j;
                                $matched = true;
                                break;
                            }
                        }

                        if (! $matched) {
                            $subUnmapped[] = $segments[$i];
                            $i++;
                        }
                    }

                    if ($subMatchedAny) {
                        foreach ($subUnmapped as $u) {
                            $unmappedTokens[] = $u;
                        }

                        continue;
                    }
                }
            }
            // Second-pass split on Arabic attached conjunction `و` (e.g. "الرياض وجدة", "الدمام والخبر")
            // or leading `و` after a comma (e.g. "الرياض، وجدة"). Only accept when every split part
            // resolves so city names starting with `و` (e.g. "وادي الدواسر", "الوجه") are never broken.
            $trimmedToken = trim($token);
            if (preg_match('/\s+و(?=\p{Arabic}{2,})/u', $trimmedToken) === 1) {
                $wawParts = array_values(array_filter(
                    array_map('trim', preg_split('/\s+و(?=\p{Arabic}{2,})/u', $trimmedToken) ?: []),
                    static fn (string $part): bool => $part !== '',
                ));

                if (count($wawParts) > 1) {
                    $wawSlugs = [];
                    $allResolved = true;

                    foreach ($wawParts as $part) {
                        $partNorm = $this->normalize($part);
                        if ($partNorm !== '' && isset($lookup[$partNorm])) {
                            $wawSlugs[] = $lookup[$partNorm];
                        } else {
                            $allResolved = false;
                            break;
                        }
                    }

                    if ($allResolved && $wawSlugs !== []) {
                        foreach ($wawSlugs as $slug) {
                            $resolved[] = $slug;
                        }

                        continue;
                    }
                }
            }

            if (preg_match('/^و(\p{Arabic}{2,}.*)$/u', $trimmedToken, $wawLeading) === 1) {
                $strippedNorm = $this->normalize($wawLeading[1]);
                if ($strippedNorm !== '' && isset($lookup[$strippedNorm])) {
                    $resolved[] = $lookup[$strippedNorm];

                    continue;
                }
            }

            $unmappedTokens[] = $trimmedToken;
        }

        if ($recordUnmapped && $unmappedTokens !== []) {
            foreach (array_unique($unmappedTokens) as $unmapped) {
                $this->recordUnmapped($unmapped);
            }
        }

        return array_values(array_unique($resolved));
    }

    /**
     * Resolve a raw string to a single canonical city slug (first match), or null.
     */
    public function resolveSingle(?string $raw, bool $recordUnmapped = true): ?string
    {
        $slugs = $this->resolve($raw, $recordUnmapped);

        return $slugs[0] ?? null;
    }

    /**
     * Return active canonical city slugs sharing the same metro_slug (excluding $slug).
     *
     * @return array<int, string>
     */
    public function metroSiblings(string $slug): array
    {
        $taxonomy = $this->loadTaxonomy();
        $canonical = $this->canonicalSlug($slug, $taxonomy);
        if ($canonical === null) {
            return [];
        }

        $metro = $taxonomy['cities'][$canonical]['metro_slug'] ?? null;
        if ($metro === null || $metro === '') {
            return [];
        }

        return array_values(array_filter(
            $taxonomy['metros'][$metro] ?? [],
            static fn (string $candidate): bool => $candidate !== $canonical,
        ));
    }

    /**
     * Return active canonical city slugs sharing the same region_slug (excluding $slug).
     *
     * @return array<int, string>
     */
    public function regionSiblings(string $slug): array
    {
        $taxonomy = $this->loadTaxonomy();
        $canonical = $this->canonicalSlug($slug, $taxonomy);
        if ($canonical === null) {
            return [];
        }

        $region = $taxonomy['cities'][$canonical]['region_slug'] ?? null;
        if ($region === null || $region === '' || in_array($region, ['remote', 'other'], true)) {
            return [];
        }

        return array_values(array_filter(
            $taxonomy['regions'][$region] ?? [],
            static fn (string $candidate): bool => $candidate !== $canonical,
        ));
    }

    /**
     * Clear both persistent cache and in-memory taxonomy cache.
     */
    public function flushCache(): void
    {
        $this->taxonomy = null;
        Cache::forget(self::CACHE_KEY);
        Cache::forget('api.cities.active.v1');
        Cache::forget(SaudiCitySeeder::CACHE_KEY);
    }

    /**
     * Split a multi-city raw string on supported delimiters while preserving
     * hyphenated transliterations like "Al-Khobar" or "Al-Ahsa".
     *
     * @return list<string>
     */
    private function splitTokens(string $raw): array
    {
        $parts = preg_split(
            '/\s*(?:\/(?:\s*(?:and|و)\s+)?|(?:,|،)\s*(?:and\s+|و\s+)?|\||&|\s+-\s+|\s+و\s+|\s+and\s+)\s*/iu',
            $raw
        ) ?: [$raw];

        return array_values(array_filter(
            array_map('trim', $parts),
            static fn (string $part): bool => $part !== '',
        ));
    }

    /**
     * @param  array{
     *     lookup: array<string, string>,
     *     cities: array<string, array{slug: string, name_en: string, region_slug: ?string, metro_slug: ?string, sort_weight: int}>,
     *     metros: array<string, list<string>>,
     *     regions: array<string, list<string>>,
     * }  $taxonomy
     */
    private function canonicalSlug(string $slug, array $taxonomy): ?string
    {
        $lower = strtolower(trim($slug));
        if ($lower === '') {
            return null;
        }

        if (isset($taxonomy['cities'][$lower])) {
            return $lower;
        }

        $normalized = $this->normalize($slug);

        return $taxonomy['lookup'][$normalized] ?? null;
    }

    private function recordUnmapped(string $rawToken): void
    {
        $value = Str::limit(trim($rawToken), 255, '');
        if ($value === '') {
            return;
        }

        if (! Schema::hasTable('unmapped_cities')) {
            return;
        }

        $now = now();

        $updated = UnmappedCity::query()
            ->where('raw_value', $value)
            ->increment('occurrences', 1, ['last_seen_at' => $now]);

        if ($updated > 0) {
            return;
        }

        try {
            UnmappedCity::query()->create([
                'raw_value' => $value,
                'occurrences' => 1,
                'last_seen_at' => $now,
            ]);
        } catch (QueryException) {
            // Handle concurrent insert race gracefully.
            UnmappedCity::query()
                ->where('raw_value', $value)
                ->increment('occurrences', 1, ['last_seen_at' => $now]);
        }
    }

    /**
     * @return array{
     *     lookup: array<string, string>,
     *     cities: array<string, array{slug: string, name_en: string, region_slug: ?string, metro_slug: ?string, sort_weight: int}>,
     *     metros: array<string, list<string>>,
     *     regions: array<string, list<string>>,
     * }
     */
    private function loadTaxonomy(): array
    {
        if ($this->taxonomy !== null) {
            return $this->taxonomy;
        }

        $cached = Cache::get(self::CACHE_KEY);
        if (is_array($cached) && isset($cached['lookup'], $cached['cities'], $cached['metros'], $cached['regions'])) {
            return $this->taxonomy = $cached;
        }

        $rows = $this->fetchActiveCityRows();
        $fromDatabase = $rows['from_database'];
        $built = $this->buildTaxonomy($rows['items']);

        if ($fromDatabase) {
            Cache::put(self::CACHE_KEY, $built, now()->addHours(6));
        }

        return $this->taxonomy = $built;
    }

    /**
     * Load active cities from DB, falling back cleanly to SaudiCitySeeder::rows()
     * if the cities table is empty (e.g. unseeded test environments).
     *
     * @return array{from_database: bool, items: list<array<string, mixed>>}
     */
    private function fetchActiveCityRows(): array
    {
        if (Schema::hasTable('cities')) {
            $dbCities = City::query()
                ->active()
                ->orderByDesc('sort_weight')
                ->orderBy('name_en')
                ->get();

            if ($dbCities->isNotEmpty()) {
                $items = [];
                foreach ($dbCities as $city) {
                    $slug = (string) ($city->slug ?: $city->code);
                    $items[] = [
                        'slug' => $slug,
                        'name_ar' => (string) $city->name_ar,
                        'name_en' => (string) $city->name_en,
                        'region_slug' => $city->region_slug ?: $city->region,
                        'metro_slug' => $city->metro_slug,
                        'aliases' => array_values(array_unique(array_merge(
                            is_array($city->aliases) ? $city->aliases : [],
                            is_array($city->synonyms) ? $city->synonyms : [],
                        ))),
                        'sort_weight' => (int) ($city->sort_weight ?? 100),
                    ];
                }

                return ['from_database' => true, 'items' => $items];
            }
        }

        $fallback = SaudiCitySeeder::rows();
        usort($fallback, static function (array $a, array $b): int {
            $weightDiff = ($b['sort_weight'] ?? 100) <=> ($a['sort_weight'] ?? 100);

            return $weightDiff !== 0 ? $weightDiff : strcmp((string) $a['name_en'], (string) $b['name_en']);
        });

        return ['from_database' => false, 'items' => $fallback];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array{
     *     lookup: array<string, string>,
     *     cities: array<string, array{slug: string, name_en: string, region_slug: ?string, metro_slug: ?string, sort_weight: int}>,
     *     metros: array<string, list<string>>,
     *     regions: array<string, list<string>>,
     * }
     */
    private function buildTaxonomy(array $items): array
    {
        $lookup = [];
        $cities = [];
        $metros = [];
        $regions = [];

        foreach ($items as $item) {
            $slug = strtolower(trim((string) ($item['slug'] ?? $item['code'] ?? '')));
            if ($slug === '' || $slug === 'other') {
                continue;
            }

            $regionSlug = isset($item['region_slug']) && $item['region_slug'] !== ''
                ? (string) $item['region_slug']
                : null;
            $metroSlug = isset($item['metro_slug']) && $item['metro_slug'] !== ''
                ? (string) $item['metro_slug']
                : null;

            $cities[$slug] = [
                'slug' => $slug,
                'name_en' => (string) ($item['name_en'] ?? $slug),
                'region_slug' => $regionSlug,
                'metro_slug' => $metroSlug,
                'sort_weight' => (int) ($item['sort_weight'] ?? 100),
            ];

            if ($metroSlug !== null) {
                $metros[$metroSlug][] = $slug;
            }
            if ($regionSlug !== null) {
                $regions[$regionSlug][] = $slug;
            }

            $terms = array_merge(
                [$slug, (string) ($item['name_ar'] ?? ''), (string) ($item['name_en'] ?? '')],
                is_array($item['aliases'] ?? null) ? $item['aliases'] : [],
                is_array($item['synonyms'] ?? null) ? $item['synonyms'] : [],
            );

            foreach ($terms as $term) {
                $normalized = $this->normalize((string) $term);
                if ($normalized !== '' && ! isset($lookup[$normalized])) {
                    $lookup[$normalized] = $slug;
                }
            }
        }

        return [
            'lookup' => $lookup,
            'cities' => $cities,
            'metros' => $metros,
            'regions' => $regions,
        ];
    }
}
