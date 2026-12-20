<?php

namespace App\Services\Notifications;

use App\Models\City;
use App\Models\CvAnalysis;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Services\Jobs\SaudiCities;
use Illuminate\Support\Facades\Schema;

/**
 * Infers and resolves a user's canonical Saudi city slug from profile,
 * generated CVs, or CV analyses when `notification_preferences.preferred_city`
 * has not been explicitly set.
 */
class CityInferenceService
{
    /**
     * Fallback metro clusters when CityResolver is unavailable or unseeded.
     *
     * @var array<string, list<string>>
     */
    private const FALLBACK_METROS = [
        'eastern_metro' => ['dammam', 'khobar', 'dhahran', 'qatif', 'jubail'],
        'makkah_metro' => ['jeddah', 'makkah', 'mecca', 'taif'],
        'asir_metro' => ['abha', 'khamis_mushait'],
    ];

    /**
     * Canonical alias pairs between legacy SaudiCities codes and CityResolver slugs.
     *
     * @var array<string, list<string>>
     */
    private const EQUIVALENT_SLUGS = [
        'mecca' => ['mecca', 'makkah'],
        'makkah' => ['makkah', 'mecca'],
        'medina' => ['medina', 'madinah'],
        'madinah' => ['madinah', 'medina'],
        'ahsa' => ['ahsa', 'al-ahsa', 'al_ahsa', 'hofuf'],
        'al-ahsa' => ['al-ahsa', 'ahsa', 'al_ahsa', 'hofuf'],
        'al_ahsa' => ['al_ahsa', 'ahsa', 'al-ahsa', 'hofuf'],
        'hofuf' => ['hofuf', 'ahsa', 'al-ahsa', 'al_ahsa'],
        'baha' => ['baha', 'al-baha', 'al_baha'],
        'al-baha' => ['al-baha', 'baha', 'al_baha'],
        'al_baha' => ['al_baha', 'baha', 'al-baha'],
        'kharj' => ['kharj', 'al-kharj', 'al_kharj'],
        'al-kharj' => ['al-kharj', 'kharj', 'al_kharj'],
        'al_kharj' => ['al_kharj', 'kharj', 'al-kharj'],
        'jouf' => ['jouf', 'al-jouf', 'al_jouf', 'sakaka'],
        'al-jouf' => ['al-jouf', 'jouf', 'al_jouf', 'sakaka'],
        'al_jouf' => ['al_jouf', 'jouf', 'al-jouf', 'sakaka'],
        'sakaka' => ['sakaka', 'jouf', 'al-jouf', 'al_jouf'],
        'qassim' => ['qassim', 'buraidah'],
        'buraidah' => ['buraidah', 'qassim'],
    ];

    /**
     * Infer a canonical city slug for a user if they haven't explicitly chosen one.
     */
    public function inferForUser(User $user): ?string
    {
        // 1. Profile canonical city_code (ignoring generic 'other').
        if (filled($user->city_code) && strtolower(trim((string) $user->city_code)) !== 'other') {
            $resolved = $this->resolveRaw((string) $user->city_code);
            if ($resolved !== null) {
                return $resolved;
            }
        }

        // 2. Profile free-text location.
        if (filled($user->location)) {
            $resolved = $this->resolveRaw((string) $user->location);
            if ($resolved !== null) {
                return $resolved;
            }
        }

        // 3. Latest GeneratedCv location or form payload.
        /** @var GeneratedCv|null $latestCv */
        $latestCv = $user->generatedCvs()
            ->latest('id')
            ->first(['id', 'location', 'form_payload']);

        if ($latestCv !== null) {
            $cvLocation = $latestCv->location;
            if (! filled($cvLocation) && is_array($latestCv->form_payload)) {
                $cvLocation = $latestCv->form_payload['location']
                    ?? $latestCv->form_payload['city']
                    ?? null;
            }
            if (is_string($cvLocation) && filled($cvLocation)) {
                $resolved = $this->resolveRaw($cvLocation);
                if ($resolved !== null) {
                    return $resolved;
                }
            }
        }

        // 4. Latest CvAnalysis resume header (first 600 chars where contact/city lives).
        /** @var CvAnalysis|null $latestAnalysis */
        $latestAnalysis = $user->cvAnalyses()
            ->latest('id')
            ->first(['id', 'resume_text']);

        if ($latestAnalysis !== null && filled($latestAnalysis->resume_text)) {
            $header = mb_substr((string) $latestAnalysis->resume_text, 0, 600);
            $resolved = $this->extractFromFreeText($header);
            if ($resolved !== null) {
                return $resolved;
            }
        }

        return null;
    }

    /**
     * Resolve a raw city string (Arabic/English/slug) to a canonical city slug.
     */
    public function resolveRaw(?string $raw): ?string
    {
        $trimmed = trim((string) $raw);
        if ($trimmed === '') {
            return null;
        }

        if ($this->hasCityResolver()) {
            /** @var object $resolver */
            $resolver = app(\App\Services\Cities\CityResolver::class);
            if (method_exists($resolver, 'resolveSingle')) {
                $slug = $resolver->resolveSingle($trimmed, false);
                if (is_string($slug) && $slug !== '') {
                    return $slug;
                }
            }
        }

        $normalized = $this->normalize($trimmed);
        if ($normalized === '') {
            return null;
        }

        if (in_array($normalized, ['remote', 'عن بعد', 'عن بُعد', 'عمل عن بعد'], true)) {
            return 'remote';
        }

        // Check cities table if available.
        if (Schema::hasTable('cities')) {
            $hasSlug = Schema::hasColumn('cities', 'slug');
            $hasCode = Schema::hasColumn('cities', 'code');
            $keyCol = $hasSlug ? 'slug' : 'code';

            $cities = City::query()->where('is_active', true)->get();
            foreach ($cities as $city) {
                $canonical = (string) ($hasSlug && filled($city->slug) ? $city->slug : ($hasCode ? $city->code : ''));
                if ($canonical === '' || $canonical === 'other') {
                    continue;
                }
                if ($this->normalize($canonical) === $normalized
                    || $this->normalize((string) $city->name_ar) === $normalized
                    || $this->normalize((string) $city->name_en) === $normalized) {
                    return $canonical;
                }
                $aliases = array_merge(
                    is_array($city->aliases ?? null) ? $city->aliases : [],
                    is_array($city->synonyms ?? null) ? $city->synonyms : [],
                );
                foreach ($aliases as $alias) {
                    if ($this->normalize((string) $alias) === $normalized) {
                        return $canonical;
                    }
                }
            }
        }

        // Fallback to SaudiCities static table.
        foreach (SaudiCities::CITIES as $code => [$arLabel, , $synonyms]) {
            if ($this->normalize($code) === $normalized || $this->normalize($arLabel) === $normalized) {
                return $code;
            }
            foreach ($synonyms as $syn) {
                if ($this->normalize($syn) === $normalized) {
                    return $code;
                }
            }
        }

        return null;
    }

    /**
     * Extract a city slug mentioned inside free-form CV text.
     */
    public function extractFromFreeText(string $text): ?string
    {
        $normalizedText = ' '.$this->normalize($text).' ';
        if (trim($normalizedText) === '') {
            return null;
        }

        // Remote is only a fallback: a concrete city anywhere in the header wins over
        // "Onsite / Remote" style work-mode lines.
        $remoteFallback = null;

        // Try direct token/line resolution via CityResolver first on header lines.
        if ($this->hasCityResolver()) {
            $lines = preg_split('/[\r\n|•·]+/u', $text) ?: [];
            $resolver = app(\App\Services\Cities\CityResolver::class);
            if (method_exists($resolver, 'resolve')) {
                foreach (array_slice($lines, 0, 10) as $line) {
                    $line = trim($line);
                    if ($line === '' || mb_strlen($line) > 80) {
                        continue;
                    }

                    // Strip location label prefixes ("Location: Al-Kharj", "الموقع: الدمام").
                    $labelled = false;
                    $stripped = preg_replace(
                        '/^\s*(?:current\s+location|location|address|city|based\s+in|الموقع|العنوان|المدينه|المدينة)\s*[:：]\s*/iu',
                        '',
                        $line,
                        1,
                        $labelCount,
                    );
                    if (is_string($stripped) && $labelCount > 0) {
                        $labelled = true;
                        $line = trim($stripped);
                        if ($line === '') {
                            continue;
                        }
                    }

                    $matches = $resolver->resolve($line, false);
                    if (! is_array($matches) || $matches === []) {
                        continue;
                    }

                    // Unlabelled partial hits on exact-only short names ("Badr, Ahmed" is a
                    // person, not the city of Badr) are ignored.
                    $isPartial = preg_match('/[,،\/|&]/u', $line) === 1
                        || str_contains($resolver->normalize($line), ' ');

                    foreach ($matches as $match) {
                        $match = (string) $match;
                        if ($match === 'remote') {
                            $remoteFallback ??= 'remote';

                            continue;
                        }
                        if (! $labelled && $isPartial && in_array($match, City::EXACT_ONLY_CODES, true)) {
                            continue;
                        }

                        return $match;
                    }
                }
            }
        }
        // Scan known SaudiCities synonyms as whole words.
        foreach (SaudiCities::CITIES as $code => [$arLabel, , $synonyms]) {
            $terms = array_merge([$arLabel], $synonyms);
            foreach ($terms as $term) {
                $needle = $this->normalize($term);
                if ($needle === '' || mb_strlen($needle) < 3) {
                    continue;
                }
                if (str_contains($normalizedText, ' '.$needle.' ')) {
                    return $this->resolveRaw($code) ?? $code;
                }
            }
        }

        return $remoteFallback;
    }

    /**
     * Return sibling city slugs in the same metro cluster (excluding $slug).
     *
     * @return list<string>
     */
    public function metroSiblings(string $slug): array
    {
        if ($this->hasCityResolver()) {
            $resolver = app(\App\Services\Cities\CityResolver::class);
            if (method_exists($resolver, 'metroSiblings')) {
                $siblings = $resolver->metroSiblings($slug);
                if (is_array($siblings) && $siblings !== []) {
                    return array_values(array_filter(array_map('strval', $siblings), fn (string $s) => $s !== $slug));
                }
            }
        }

        $aliases = $this->equivalentSlugs($slug);
        foreach (self::FALLBACK_METROS as $members) {
            if (array_intersect($aliases, $members) !== []) {
                return array_values(array_diff($members, $aliases));
            }
        }

        return [];
    }

    /**
     * Return sibling city slugs in the same Saudi region (excluding $slug).
     *
     * @return list<string>
     */
    public function regionSiblings(string $slug): array
    {
        if ($this->hasCityResolver()) {
            $resolver = app(\App\Services\Cities\CityResolver::class);
            if (method_exists($resolver, 'regionSiblings')) {
                $siblings = $resolver->regionSiblings($slug);
                if (is_array($siblings) && $siblings !== []) {
                    return array_values(array_filter(array_map('strval', $siblings), fn (string $s) => $s !== $slug));
                }
            }
        }

        if (Schema::hasTable('cities')) {
            $hasSlug = Schema::hasColumn('cities', 'slug');
            $hasRegionSlug = Schema::hasColumn('cities', 'region_slug');
            $keyCol = $hasSlug ? 'slug' : 'code';
            $regionCol = $hasRegionSlug ? 'region_slug' : 'region';

            $city = City::query()->whereIn($keyCol, $this->equivalentSlugs($slug))->first();
            if ($city !== null && filled($city->{$regionCol})) {
                return City::query()
                    ->where('is_active', true)
                    ->where($regionCol, $city->{$regionCol})
                    ->whereNotIn($keyCol, $this->equivalentSlugs($slug))
                    ->pluck($keyCol)
                    ->filter()
                    ->map(fn ($v) => (string) $v)
                    ->values()
                    ->all();
            }
        }

        foreach ($this->equivalentSlugs($slug) as $candidate) {
            if (isset(SaudiCities::CITIES[$candidate])) {
                $region = SaudiCities::CITIES[$candidate][1];

                return array_values(array_diff(
                    SaudiCities::codesInRegion($region),
                    $this->equivalentSlugs($slug),
                ));
            }
        }

        return [];
    }

    /**
     * Return Arabic and English display names for a canonical city slug.
     *
     * @return array{ar: string, en: string}
     */
    public function cityLabels(string $slug): array
    {
        $normalizedSlug = strtolower(trim($slug));
        if ($normalizedSlug === 'remote') {
            return ['ar' => 'عن بُعد', 'en' => 'Remote'];
        }

        if (Schema::hasTable('cities')) {
            $hasSlug = Schema::hasColumn('cities', 'slug');
            $keyCol = $hasSlug ? 'slug' : 'code';
            $city = City::query()->where($keyCol, $normalizedSlug)->first()
                ?? City::query()->whereIn($keyCol, $this->equivalentSlugs($normalizedSlug))->first();
            if ($city !== null) {
                return [
                    'ar' => (string) $city->name_ar,
                    'en' => (string) $city->name_en,
                ];
            }
        }

        foreach ($this->equivalentSlugs($normalizedSlug) as $candidate) {
            if (isset(SaudiCities::CITIES[$candidate])) {
                return [
                    'ar' => SaudiCities::CITIES[$candidate][0],
                    'en' => ucwords(str_replace(['_', '-'], ' ', $slug)),
                ];
            }
        }

        $pretty = ucwords(str_replace(['_', '-'], ' ', $slug));

        return ['ar' => $pretty, 'en' => $pretty];
    }

    /**
     * Return equivalent canonical slugs/codes for matching across schemas.
     *
     * @return list<string>
     */
    public function equivalentSlugs(string $slug): array
    {
        $slug = strtolower(trim($slug));

        return self::EQUIVALENT_SLUGS[$slug] ?? [$slug];
    }

    private function hasCityResolver(): bool
    {
        return class_exists(\App\Services\Cities\CityResolver::class);
    }

    private function normalize(string $value): string
    {
        $value = mb_strtolower(trim($value), 'UTF-8');
        $value = preg_replace('/[\p{Mn}\x{0640}]/u', '', $value) ?? $value;
        $value = strtr($value, [
            'أ' => 'ا',
            'إ' => 'ا',
            'آ' => 'ا',
            'ٱ' => 'ا',
            'ة' => 'ه',
            'ى' => 'ي',
        ]);
        $value = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $value) ?? $value;
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));
        $value = preg_replace(
            '/(?:^|\s)(?:kingdom\s+of\s+saudi\s+arabia|saudi\s+arabia|ksa|المملكه\s+العربيه\s+السعوديه|السعوديه)(?=$|\s)/iu',
            ' ',
            $value
        ) ?? $value;
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));
        $value = preg_replace('/(?:^|\s)\Kال(?=\p{Arabic}{2,})/u', '', $value) ?? $value;

        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }
}
