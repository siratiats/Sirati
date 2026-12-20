<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

class JobTitle extends Model
{
    /** Cache key of the active job-title list served by MobileContentController. */
    public const ACTIVE_CACHE_KEY = 'mobile.job_titles.active.v1';

    protected $fillable = [
        'slug',
        'name_ar',
        'name_en',
        'category',
        'keywords',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'keywords' => 'array',
            'is_active' => 'boolean',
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
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function isOther(): bool
    {
        return $this->slug === 'other';
    }
}
