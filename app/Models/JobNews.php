<?php

namespace App\Models;

use App\Services\Cities\CityResolver;
use App\Services\Jobs\ApplyLinkExtractor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class JobNews extends Model
{
    /**
     * External source prefixes trusted for Google for Jobs `JobPosting` JSON-LD
     * and public search indexing. Unverified / Telegram-scraped rows stay
     * `noindex` without JSON-LD to avoid structured-data manual actions.
     *
     * @var list<string>
     */
    public const ATS_SEO_PREFIXES = [
        'workable',
        'greenhouse',
        'smartrecruiters',
        'lever',
        'ashby',
        'remotive',
    ];
    protected $fillable = [
        'language',
        'title',
        'company',
        'location',
        'city',
        'city_raw',
        'city_slugs',
        'is_remote',
        'body',
        'category',
        'job_title_id',
        'url',
        'apply_url',
        'apply_email',
        'fingerprint',
        'published_at',
        'valid_from',
        'valid_until',
        'sort_order',
        'is_published',
        'source',
        'source_row_key',
        'external_source',
        'external_id',
        'is_verified',
        'source_type',
        'employment_type',
        'experience_level',
        'salary_min',
        'salary_max',
        'skills_required',
        'ai_enriched_at',
        'link_checked_at',
    ];

    protected function casts(): array
    {
        return [
            'published_at' => 'datetime',
            'valid_from' => 'date',
            'valid_until' => 'date',
            'is_published' => 'boolean',
            'is_remote' => 'boolean',
            'is_verified' => 'boolean',
            'job_title_id' => 'integer',
            'salary_min' => 'integer',
            'salary_max' => 'integer',
            'skills_required' => 'array',
            'city_slugs' => 'array',
            'ai_enriched_at' => 'datetime',
            'link_checked_at' => 'datetime',
        ];
    }

    public static function latestNewsCacheKey(string $language): string
    {
        return "mobile.latest_news.{$language}.v1";
    }

    public static function sanitizedBodyCacheKey(int $id, int $updatedAtTimestamp): string
    {
        return "job_news_sanitized:{$id}:{$updatedAtTimestamp}";
    }

    public static function flushLatestNewsCache(): void
    {
        foreach (['ar', 'en'] as $language) {
            Cache::forget(self::latestNewsCacheKey($language));
        }
    }

    public static function flushSanitizedBodyCache(self $job): void
    {
        $timestamps = [];
        if ($job->updated_at !== null) {
            $timestamps[] = $job->updated_at->getTimestamp();
        }
        $originalUpdatedAt = $job->getOriginal('updated_at');
        if ($originalUpdatedAt instanceof \DateTimeInterface) {
            $timestamps[] = $originalUpdatedAt->getTimestamp();
        } elseif (is_string($originalUpdatedAt) && $originalUpdatedAt !== '') {
            $parsed = strtotime($originalUpdatedAt);
            if ($parsed !== false) {
                $timestamps[] = $parsed;
            }
        }

        foreach (array_unique($timestamps) as $timestamp) {
            Cache::forget(self::sanitizedBodyCacheKey((int) $job->id, (int) $timestamp));
        }
    }

    protected static function booted(): void
    {
        $flush = static function (self $job): void {
            self::flushLatestNewsCache();
            self::flushSanitizedBodyCache($job);
        };

        static::saved($flush);
        static::deleted($flush);

        static::saving(function (self $job): void {
            $location = trim((string) $job->location);
            $city = trim((string) $job->city);
            $locationChanged = $job->isDirty('location');
            $cityChanged = $job->isDirty('city');
            $cityOrLocationChanged = $locationChanged || $cityChanged;
            $onlyCityChanged = $cityChanged && ! $locationChanged;

            if (! $job->isDirty('city_raw') && ($cityOrLocationChanged || $job->city_raw === null || trim((string) $job->city_raw) === '')) {
                // Prefer non-blank location over lossy legacy single-value city, except
                // when an update explicitly modifies only `city` without touching `location`.
                $fallbackRaw = $onlyCityChanged
                    ? ($city !== '' ? $city : $location)
                    : ($location !== '' ? $location : $city);
                $job->city_raw = $fallbackRaw !== '' ? Str::limit($fallbackRaw, 255, '') : null;
            }

            $shouldResolve = ! $job->isDirty('city_slugs')
                && (
                    $job->city_slugs === null
                    || $cityOrLocationChanged
                    || $job->isDirty(['city_raw', 'is_remote'])
                );

            if (! $shouldResolve) {
                return;
            }

            $resolver = app(CityResolver::class);
            $cityRaw = trim((string) $job->city_raw);
            $primaryRaw = $cityRaw !== ''
                ? $cityRaw
                : ($onlyCityChanged ? ($city !== '' ? $city : $location) : ($location !== '' ? $location : $city));

            $slugs = $primaryRaw !== '' ? $resolver->resolve($primaryRaw) : [];

            // If primary raw (e.g. location="Saudi Arabia") yielded no slugs, fall back to the other field.
            if ($slugs === []) {
                $secondaryRaw = $primaryRaw === $location ? $city : $location;
                if ($secondaryRaw !== '' && $secondaryRaw !== $primaryRaw) {
                    $slugs = $resolver->resolve($secondaryRaw, false);
                }
            }

            if ($job->is_remote && ! in_array('remote', $slugs, true)) {
                $slugs[] = 'remote';
            }

            $job->city_slugs = array_values(array_unique($slugs));
        });
    }

    /**
     * Identity of a vacancy across sources, so one job reposted by several
     * channels is stored once. Spelling noise (diacritics, tatweel, alef/ya/
     * ta-marbuta forms, case, punctuation, emoji) does not change it.
     *
     * The employer anchors the identity; without one, the apply destination
     * does. With neither (or a title too short to tell vacancies apart) it is
     * null and the post is never merged: two "مطلوب مهندس كهرباء في الدمام"
     * posts from unnamed employers may be different jobs.
     */
    public static function fingerprintFor(?string $title, ?string $company, ?string $city, ?string $destination = null): ?string
    {
        $normalize = static function (?string $value): string {
            $value = mb_strtolower(trim((string) $value), 'UTF-8');
            $value = preg_replace('/[\p{Mn}\x{0640}]/u', '', $value);
            $value = strtr($value, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ئ' => 'ي', 'ؤ' => 'و', 'ة' => 'ه']);
            $value = preg_replace('/[^\p{L}\p{N}]+/u', ' ', (string) $value);

            return trim((string) preg_replace('/\s+/u', ' ', (string) $value));
        };

        $normalizedTitle = $normalize($title);
        $titleChars = mb_strlen(str_replace(' ', '', $normalizedTitle));
        $anchor = $normalize($company);
        $normalizedCity = $normalize($city);

        // Short clear titles like "مدير متجر" (8 chars) or "محاسب" (5 chars) are
        // uniquely identifiable when both employer AND city are present; otherwise
        // keep the 10-char minimum so generic headers aren't over-merged.
        $minTitleChars = ($anchor !== '' && $normalizedCity !== '') ? 4 : 10;
        if ($titleChars < $minTitleChars) {
            return null;
        }

        if ($anchor === '') {
            $destination = self::normalizeDestination($destination);
            if ($destination === null) {
                return null;
            }
            $anchor = 'dest:'.$destination;
        }

        return sha1($normalizedTitle.'|'.$anchor.'|'.$normalizedCity);
    }

    /**
     * Comparable form of an apply destination. Emails and URL scheme/host are
     * case-insensitive; `www.`, a trailing slash and tracking pairs (utm_*,
     * fbclid, gclid) do not matter. Everything else is kept verbatim: path and
     * query case, other query pairs in order, and the fragment (hash-routed
     * career sites put the requisition there: `/#/jobs/101`).
     */
    public static function normalizeDestination(?string $destination): ?string
    {
        $destination = trim((string) $destination);
        if ($destination === '') {
            return null;
        }
        $parts = str_contains($destination, '://') ? parse_url($destination) : false;
        if (! is_array($parts) || ! isset($parts['host'])) {
            return mb_strtolower($destination);
        }

        $host = preg_replace('/^www\./', '', strtolower($parts['host']));
        $path = rtrim((string) ($parts['path'] ?? ''), '/');
        // Raw pairs, not parse_str (which turns "req.id" into "req_id").
        $pairs = array_filter(
            explode('&', (string) ($parts['query'] ?? '')),
            fn (string $pair): bool => $pair !== ''
                && ! preg_match('/^(?:utm_[^=]*|fbclid|gclid)(?:=|$)/i', $pair),
        );
        $query = $pairs === [] ? '' : '?'.implode('&', $pairs);
        $fragment = isset($parts['fragment']) && $parts['fragment'] !== '' ? '#'.$parts['fragment'] : '';

        return strtolower((string) ($parts['scheme'] ?? 'https')).'://'.$host.$path.$query.$fragment;
    }

    public function jobTitle()
    {
        return $this->belongsTo(JobTitle::class, 'job_title_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        $today = today();

        return $query
            ->where('is_published', true)
            ->where(fn (Builder $q) => $q->whereNull('valid_from')->orWhereDate('valid_from', '<=', $today))
            ->where(fn (Builder $q) => $q->whereNull('valid_until')->orWhereDate('valid_until', '>=', $today));
    }

    public function scopeVerified(Builder $query): Builder
    {
        return $query->where('is_verified', true);
    }

    public function scopeSourceType(Builder $query, string $type): Builder
    {
        return $query->where('source_type', $type);
    }

    public function publicSlug(): string
    {
        $raw = trim(implode(' ', array_filter([
            $this->title,
            $this->company,
        ])));
        $slug = Str::slug($raw, '-', 'en');
        if ($slug === '') {
            return '';
        }

        $limited = mb_substr($slug, 0, 64);

        return trim($limited, '-');
    }

    public function publicPath(): string
    {
        $slug = $this->publicSlug();

        return '/jobs/'.$this->id.($slug !== '' ? '-'.$slug : '');
    }

    public function publicUrl(): string
    {
        return rtrim((string) config('app.public_url', 'https://siratie.com'), '/').$this->publicPath();
    }

    /**
     * True only when this active listing comes directly from a structured ATS /
     * verified publisher feed with a valid external apply URL.
     */
    public function isAtsVerifiedForSeo(): bool
    {
        if (! $this->is_published) {
            return false;
        }

        $today = today();
        if ($this->valid_from !== null && $this->valid_from->gt($today)) {
            return false;
        }
        if ($this->valid_until !== null && $this->valid_until->lt($today)) {
            return false;
        }

        if ($this->apply_url === null || ! app(ApplyLinkExtractor::class)->isAllowedApplyUrl($this->apply_url)) {
            return false;
        }

        $source = strtolower(trim((string) ($this->external_source ?? '')));
        if ($source === '') {
            return (bool) $this->is_verified;
        }

        foreach (self::ATS_SEO_PREFIXES as $prefix) {
            if ($source === $prefix || str_starts_with($source, $prefix.'_')) {
                return true;
            }
        }

        return false;
    }
}
