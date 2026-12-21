<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class EducationContent extends Model
{
    protected $fillable = [
        'language',
        'type',
        'title',
        'body',
        'duration_label',
        'target_role',
        'badge',
        'button_label',
        'icon',
        'sort_order',
        'is_featured',
        'is_published',
    ];

    public static function cacheKey(string $language): string
    {
        return "mobile.education.{$language}.v1";
    }

    public static function flushCache(): void
    {
        foreach (['ar', 'en'] as $language) {
            Cache::forget(self::cacheKey($language));
        }
    }

    protected static function booted(): void
    {
        static::saved(static fn () => self::flushCache());
        static::deleted(static fn () => self::flushCache());
    }

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'is_featured' => 'boolean',
            'is_published' => 'boolean',
        ];
    }
}
