<?php

namespace App\Services\Jobs;

use App\Models\JobTitle;
use App\Services\AtsScoringService;
use Illuminate\Support\Collection;

class JobTaxonomyMatcher
{
    /**
     * Cache active job title taxonomy in memory for fast matching.
     *
     * @var Collection<int, JobTitle>|null
     */
    private ?Collection $taxonomy = null;

    /** Phrases that mark a post as remote work (normalised). */
    private const REMOTE_TERMS = ['عن بعد', 'عن_بعد', 'remote', 'work from home', 'telecommute'];

    /** Phrases followed by where the job is (normalised text). */
    private const WORKPLACE_CUE = '/(?:مقر|مكان|موقع|مدينه)\s+العمل\s*[:：]?|(?<!\p{L})(?:لل|ال)?عمل\s+(?:في|ب)|\x{1F4CD}|(?<![a-z])(?:work location|job location|location|based in)\s*[:：]?/u';

    /**
     * Match a job posting's title and text against the active JobTitle taxonomy.
     *
     * @return array{job_title_id: ?int, category: string, city: ?string, is_remote: bool}
     */
    public function match(string $title, string $body = '', ?string $location = ''): array
    {
        $jobTitle = $this->resolveJobTitle($title, $body);
        $cityInfo = $this->detectCity($location, $title.' '.$body);

        return [
            'job_title_id' => $jobTitle?->id,
            'category' => $jobTitle?->category ?? AtsScoringService::inferCategory($title),
            'city' => $cityInfo['city'],
            'is_remote' => $cityInfo['is_remote'],
        ];
    }

    public function resolveJobTitle(string $title, string $body = ''): ?JobTitle
    {
        $taxonomy = $this->getTaxonomy();
        $cleanTitle = $this->normalizeText($title);
        $cleanBody = $this->normalizeText($body);
        $combinedText = $cleanTitle.' '.mb_substr($cleanBody, 0, 1000, 'UTF-8');

        $bestMatch = null;
        $highestScore = 0;
        $bestNameLength = 0;

        foreach ($taxonomy as $job) {
            // "Other" is a user choice, never an automatic match.
            if ($job->slug === 'other') {
                continue;
            }

            $score = 0;
            $nameLength = 0;

            // Exact name beats containment; a longer contained name is more specific.
            foreach ([$this->normalizeText($job->name_ar), $this->normalizeText($job->name_en)] as $name) {
                if ($name === '') {
                    continue;
                }
                if ($cleanTitle === $name) {
                    $score = max($score, 100);
                } elseif ($this->containsPhrase($cleanTitle, $name)) {
                    $score = max($score, 20);
                } elseif ($this->containsPhrase($combinedText, $name)) {
                    $score = max($score, 10);
                } else {
                    continue;
                }
                $nameLength = max($nameLength, mb_strlen($name, 'UTF-8'));
            }

            // Keyword hits; a multi-word phrase in the title counts per word.
            $keywords = $job->keywords ?: [];
            foreach ($keywords as $kw) {
                $kwClean = $this->normalizeText($kw);
                if ($kwClean === '' || mb_strlen($kwClean) < 2) continue;

                if ($this->containsPhrase($cleanTitle, $kwClean)) {
                    $score += 8 * count(preg_split('/\s+/u', $kwClean) ?: [$kwClean]);
                } elseif ($this->containsPhrase($combinedText, $kwClean)) {
                    $score += 3;
                }
            }

            // Ties keep the earlier title (taxonomy is ordered by sort_order, id).
            if ($score > $highestScore || ($score === $highestScore && $score > 0 && $nameLength > $bestNameLength)) {
                $highestScore = $score;
                $bestNameLength = $nameLength;
                $bestMatch = $job;
            }
        }

        // Require a minimum confidence score of 3
        return $highestScore >= 3 ? $bestMatch : null;
    }

    /**
     * Whole-word/phrase match on normalized text. Allows Arabic attached prefixes
     * (ال، و، ب، ل) and common suffixes (ه، ات، ين، ون) so "الصيدلي" matches "صيدلي".
     */
    private function containsPhrase(string $haystack, string $phrase): bool
    {
        $pattern = '/(?<![\p{L}\p{N}])(?:وال|بال|لل|ال|و|ب|ل)?'
            .preg_quote($phrase, '/')
            .'(?:ه|ات|ين|ون)?(?![\p{L}\p{N}])/u';

        return (bool) preg_match($pattern, $haystack);
    }

    /**
     * The city a post is in. A city right after a workplace phrase ("مقر
     * العمل", "للعمل في", "📍") wins over one mentioned elsewhere (a head
     * office, an earlier branch); otherwise the earliest city named in
     * [$location] then [$fallbackText]. Names match as whole words (an
     * attached و/ب/ل/ف is allowed, so "بالرياض" is Riyadh but "الخبرة" is not
     * Khobar). A province ("المنطقة الشرقية") counts only when no city is named.
     *
     * @return array{city: ?string, is_remote: bool}
     */
    public function detectCity(?string $location, string $fallbackText = ''): array
    {
        $haystack = $this->normalizeText(($location ?? '').' '.$fallbackText);

        $isRemote = false;
        foreach (self::REMOTE_TERMS as $term) {
            $isRemote = $isRemote || str_contains($haystack, $term);
        }

        $city = null;
        if (preg_match_all(self::WORKPLACE_CUE, $haystack, $cues, PREG_OFFSET_CAPTURE)) {
            foreach ($cues[0] as [$cue, $offset]) {
                // An explicit label ("مقر العمل:", "📍", "Location:") may be
                // followed by a list; "للعمل في" names the place right away,
                // so only its next few words up to punctuation count.
                $window = (string) preg_split('/[\n،,.؛;:]/u', mb_strcut($haystack, $offset + strlen($cue), 120, 'UTF-8'))[0];
                if (preg_match('/عمل\s+(?:في|ب)$/u', $cue)) {
                    $window = implode(' ', array_slice(preg_split('/\s+/u', trim($window)) ?: [], 0, 3));
                }
                $city = $this->firstNamed($this->maskProvinces($window), SaudiCities::CITIES) ?? $this->firstNamed($window, SaudiCities::PROVINCES);
                if ($city !== null) {
                    break;
                }
            }
        }

        return [
            'city' => $city
                ?? $this->firstNamed($this->maskProvinces($haystack), SaudiCities::CITIES)
                ?? $this->firstNamed($haystack, SaudiCities::PROVINCES),
            'is_remote' => $isRemote,
        ];
    }

    /**
     * Blank out province names ("منطقة مكة المكرمة") so the city words inside
     * them are not read as cities: "منطقة مكة المكرمة - جدة" is Jeddah.
     */
    private function maskProvinces(string $haystack): string
    {
        foreach (SaudiCities::PROVINCES as [, , $names]) {
            foreach ($names as $name) {
                $haystack = (string) preg_replace($this->namePattern($name), ' ', $haystack);
            }
        }

        return $haystack;
    }

    private function namePattern(string $name): string
    {
        $name = $this->normalizeText($name);
        $alternatives = '(?:[وبلف])?(?:[بل])?'.preg_quote($name, '/');
        // "ال" collapses to "لل" after the preposition ل: "للرياض".
        if (str_starts_with($name, 'ال')) {
            $alternatives .= '|(?:[وبف])?لل'.preg_quote(substr($name, strlen('ال')), '/');
        }

        return '/(?<![\p{L}\p{N}])(?:'.$alternatives.')(?![\p{L}\p{N}])/u';
    }

    /**
     * @param  array<string, array{0: string, 1: string, 2: list<string>}>  $table
     */
    private function firstNamed(string $haystack, array $table): ?string
    {
        $best = null;
        $bestOffset = PHP_INT_MAX;

        foreach ($table as $code => [, , $names]) {
            foreach ($names as $name) {
                $pattern = $this->namePattern($name);
                if (preg_match($pattern, $haystack, $m, PREG_OFFSET_CAPTURE) && $m[0][1] < $bestOffset) {
                    $best = $code;
                    $bestOffset = $m[0][1];
                }
            }
        }

        return $best;
    }

    /** The location shown for [$text]: its city or province, remote, or the country. */
    public function locationLabel(string $text): string
    {
        $cityMatch = $this->detectCity($text);
        if ($cityMatch['city'] !== null) {
            return SaudiCities::label($cityMatch['city']) ?? 'المملكة العربية السعودية';
        }

        return $cityMatch['is_remote'] ? 'عن بُعد (Remote)' : 'المملكة العربية السعودية';
    }

    public function normalizeText(?string $text): string
    {
        if ($text === null) return '';

        $text = mb_strtolower(trim($text), 'UTF-8');
        // Drop Arabic diacritics and tatweel ("عن بُعد" is "عن بعد").
        $text = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $text);
        // Normalize Arabic letters: أ/إ/آ -> ا, ة -> ه, ى -> ي
        $text = preg_replace('/[أإآ]/u', 'ا', $text);
        $text = preg_replace('/[ة]/u', 'ه', $text);
        $text = preg_replace('/[ى]/u', 'ي', $text);

        return (string) $text;
    }

    private function getTaxonomy(): Collection
    {
        return JobTitle::query()->active()->orderBy('sort_order')->orderBy('id')->get();
    }
}
