<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EducationWaitlistEntry extends Model
{
    public const PLATFORMS = ['ios', 'android', 'web', 'unknown'];

    protected $fillable = [
        'user_id',
        'name',
        'phone',
        'email',
        'region',
        'platform',
        'app_version',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function normalizePlatform(?string $platform): string
    {
        $normalized = strtolower(trim((string) $platform));

        return in_array($normalized, ['ios', 'android', 'web'], true) ? $normalized : 'unknown';
    }
}
