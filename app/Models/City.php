<?php

namespace App\Models;

use App\Services\Cities\CityResolver;
use Database\Seeders\SaudiCitySeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

class City extends Model
{
    /**
     * Short/common Arabic city names that must match the whole location field
     * (Pass 1 exact match) rather than substring/token containment inside
     * longer phrases (e.g. "جامعة أم القرى", "بدر العتيبي", "الدرب الأحمر").
     *
     * @var list<string>
     */
    public const EXACT_ONLY_CODES = [
        'qura',
        'badr',
        'thar',
        'darb',
        'baish',
        'lith',
        'ais',
        'haql',
        'aqiq',
        'qilwah',
        'bariq',
        'damad',
        'remote',
        'marat',
        'rumah',
    ];

    /**
     * Short synonyms (given names / common words) that may only match the
     * whole location field, never as a token inside a longer phrase
     * (e.g. "ليلى العتيبي" is a person, not the Aflaj city).
     * Compared after {@see self::normalizeText()}.
     *
     * @var list<string>
     */
    public const EXACT_ONLY_SYNONYMS = [
        'ليلي',
        'layla',
    ];

    protected $fillable = [
        'code',
        'slug',
        'name_ar',
        'name_en',
        'region',
        'region_slug',
        'metro_slug',
        'province_ar',
        'province_en',
        'synonyms',
        'aliases',
        'sort_weight',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'synonyms' => 'array',
            'aliases' => 'array',
            'sort_weight' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $city): void {
            if (($city->slug === null || $city->slug === '') && is_string($city->code) && $city->code !== '') {
                $city->slug = $city->code;
            } elseif (($city->code === null || $city->code === '') && is_string($city->slug) && $city->slug !== '') {
                $city->code = $city->slug;
            }

            if ($city->region === null || $city->region === '') {
                $city->region = 'other';
            }

            if ($city->aliases === null && is_array($city->synonyms)) {
                $city->aliases = $city->synonyms;
            } elseif ($city->synonyms === null && is_array($city->aliases)) {
                $city->synonyms = $city->aliases;
            }

            if ($city->sort_weight === null) {
                $city->sort_weight = 100;
            }
        });

        $flush = static function (): void {
            Cache::forget(SaudiCitySeeder::CACHE_KEY);
            Cache::forget('api.cities.active.v1');
            Cache::forget('mobile.cities.active.v1');
            Cache::forget(CityResolver::CACHE_KEY);
        };

        static::saved($flush);
        static::deleted($flush);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('name_ar');
    }

    public function scopeOrderedByWeight(Builder $query): Builder
    {
        return $query->orderByDesc('sort_weight')->orderBy('name_en');
    }

    public function isOther(): bool
    {
        return $this->code === 'other';
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'city_code', 'code');
    }

    /**
     * Normalises Arabic/English city strings so orthography variants
     * (أ/إ/آ, ة/ه, ى/ي, diacritics, punctuation) compare uniformly.
     */
    public static function normalizeText(string $value): string
    {
        $clean = mb_strtolower(trim($value), 'UTF-8');
        if ($clean === '') {
            return '';
        }

        // Strip Arabic tashkeel and tatweel.
        $clean = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $clean) ?? $clean;
        // Normalise Alef forms, Taa Marbuta and Alef Maksura.
        $clean = strtr($clean, [
            'أ' => 'ا',
            'إ' => 'ا',
            'آ' => 'ا',
            'ٱ' => 'ا',
            'ة' => 'ه',
            'ى' => 'ي',
        ]);
        // Replace punctuation/separators with spaces and collapse whitespace.
        $clean = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $clean) ?? $clean;

        return trim(preg_replace('/\s+/u', ' ', $clean) ?? $clean);
    }

    /**
     * @return list<string>
     */
    private static function exactOnlySynonyms(): array
    {
        static $normalized = null;

        return $normalized ??= array_map(
            static fn (string $s): string => self::normalizeText($s),
            self::EXACT_ONLY_SYNONYMS,
        );
    }

    /**
     * Resolves free-text user locations (e.g. "الرياض، السعودية", "جده",
     * "Riyadh, KSA") to an active canonical Saudi city row, or null.
     *
     * Pass a preloaded active city collection when resolving in loops
     * (such as users:backfill-cities) to avoid repeated table queries.
     *
     * @param  Collection<int, self>|null  $cities
     */
    public static function resolveFromFreeText(?string $raw, ?Collection $cities = null): ?self
    {
        $normalized = self::normalizeText((string) $raw);
        if ($normalized === '') {
            return null;
        }

        $cities ??= self::query()
            ->active()
            ->where('code', '!=', 'other')
            ->ordered()
            ->get();

        if ($cities->isEmpty()) {
            return null;
        }

        $candidates = [];

        // Pass 1: exact match against code, names, or synonyms (all cities).
        foreach ($cities as $city) {
            if ($city->code === 'other') {
                continue;
            }
            if ($normalized === self::normalizeText((string) $city->code)) {
                return $city;
            }

            $allowContainment = ! in_array($city->code, self::EXACT_ONLY_CODES, true);
            $names = array_merge(
                [$city->name_ar, $city->name_en],
                is_array($city->synonyms) ? $city->synonyms : [],
            );

            foreach ($names as $name) {
                $needle = self::normalizeText((string) $name);
                if ($needle === '') {
                    continue;
                }
                if ($normalized === $needle) {
                    return $city;
                }
                if (
                    $allowContainment
                    && mb_strlen($needle, 'UTF-8') >= 3
                    && ! in_array($needle, self::exactOnlySynonyms(), true)
                ) {
                    $candidates[] = ['city' => $city, 'needle' => $needle];
                }
            }
        }

        // Pass 2: whole-word token match (longest needle wins so "خميس مشيط" or
        // "حفر الباطن" matches before shorter names).
        usort($candidates, static function (array $a, array $b): int {
            $lenDiff = mb_strlen($b['needle'], 'UTF-8') <=> mb_strlen($a['needle'], 'UTF-8');

            return $lenDiff !== 0 ? $lenDiff : ($a['city']->sort_order <=> $b['city']->sort_order);
        });

        foreach ($candidates as $candidate) {
            $needle = $candidate['needle'];
            $isArabic = preg_match('/\p{Arabic}/u', $needle) === 1;
            $quoted = preg_quote($needle, '/');

            if ($isArabic && str_starts_with($needle, 'ال') && mb_strlen($needle, 'UTF-8') > 4) {
                // Allow prefix+ال (e.g. "بالرياض", "والدمام") and contracted "لل" + stem (e.g. "للرياض").
                $stem = preg_quote(mb_substr($needle, 2, null, 'UTF-8'), '/');
                $body = '(?:(?:[وبفكل])?'.$quoted.'|لل'.$stem.')';
            } elseif ($isArabic) {
                $body = '(?:[وبفكل])?'.$quoted;
            } else {
                $body = $quoted;
            }

            $pattern = '/(?:^|\s)'.$body.'(?:\s|$)/u';
            if (preg_match($pattern, $normalized) === 1) {
                return $candidate['city'];
            }
        }

        return null;
    }
}
