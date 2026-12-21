<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

/**
 * A language the mobile app can show. Strings go live only through a publish, which bumps `version`;
 * the public strings payload, its cache entry and its ETag are all keyed by that version.
 */
class AppLanguage extends Model
{
    public const DIRECTIONS = ['ltr', 'rtl'];

    public const ENABLED_CACHE_KEY = 'app_languages:enabled:v1';

    public const ENABLED_CACHE_TTL_SECONDS = 43200; // 12 hours

    protected $fillable = [
        'code',
        'name',
        'native_name',
        'direction',
        'fallback_code',
        'is_enabled',
        'is_default',
        'sort_order',
        'version',
        'published_at',
    ];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'is_default' => 'boolean',
            'sort_order' => 'integer',
            'version' => 'integer',
            'published_at' => 'datetime',
        ];
    }

    public function translations(): HasMany
    {
        return $this->hasMany(AppTranslation::class, 'language_code', 'code');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(AppTranslationRevision::class, 'language_code', 'code');
    }

    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('is_enabled', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('code');
    }

    /** The fallback the app should use, never the language itself. */
    public function effectiveFallback(): ?string
    {
        $fallback = $this->fallback_code;

        return ($fallback === null || $fallback === '' || $fallback === $this->code) ? null : $fallback;
    }

    public function etag(): string
    {
        return '"'.$this->code.'-'.$this->version.'"';
    }

    /**
     * Enabled languages in display order, cached as plain raw attribute arrays
     * for safe serialization across Redis and array cache stores.
     *
     * @return Collection<int, self>
     */
    public static function cachedEnabled(): Collection
    {
        $rows = Cache::remember(
            self::ENABLED_CACHE_KEY,
            self::ENABLED_CACHE_TTL_SECONDS,
            static fn (): array => static::query()
                ->enabled()
                ->ordered()
                ->get()
                ->map(static fn (self $language): array => $language->getAttributes())
                ->values()
                ->all(),
        );

        return static::hydrate($rows);
    }

    public static function forgetEnabledCache(): void
    {
        Cache::forget(self::ENABLED_CACHE_KEY);
    }

    /**
     * Invalidate cached enabled languages on bulk Eloquent query updates and
     * deletes, which bypass model observer events.
     */
    public function newEloquentBuilder($query): Builder
    {
        return new class($query) extends Builder
        {
            public function update(array $values): int
            {
                $affected = parent::update($values);
                if ($affected > 0) {
                    AppLanguage::forgetEnabledCache();
                }

                return $affected;
            }

            public function delete(): mixed
            {
                $affected = parent::delete();
                if ($affected) {
                    AppLanguage::forgetEnabledCache();
                }

                return $affected;
            }
        };
    }
}
