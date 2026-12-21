<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;

class CvTemplate extends Model
{
    use SoftDeletes;

    /** Cache key of the active CV template list served by MobileContentController. */
    public const ACTIVE_CACHE_KEY = 'mobile.cv_templates.active.v1';

    protected $fillable = [
        'name_ar',
        'name_en',
        'slug',
        'renderer_key',
        'preview_image_path',
        'language_direction',
        'supported_languages',
        'supported_sections',
        'color_tokens',
        'config_json',
        'is_active',
        'is_default',
        'is_premium',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'supported_languages' => 'array',
            'supported_sections' => 'array',
            'color_tokens' => 'array',
            'config_json' => 'array',
            'is_active' => 'boolean',
            'is_default' => 'boolean',
            'is_premium' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        $flush = static function (): void {
            Cache::forget(self::ACTIVE_CACHE_KEY);
        };

        static::saved($flush);
        static::deleted($flush);
        static::restored($flush);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('name_ar');
    }

    public function supportsLanguage(string $language): bool
    {
        $languages = $this->supported_languages ?: ['ar', 'en'];

        return in_array($language, $languages, true);
    }

    public function displayName(string $language): string
    {
        return $language === 'en' ? $this->name_en : $this->name_ar;
    }

    public function isPremium(): bool
    {
        return (bool) ($this->is_premium ?? $this->config_json['is_premium'] ?? false);
    }
}
