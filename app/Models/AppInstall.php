<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AppInstall extends Model
{
    public const PLATFORMS = ['ios', 'android'];

    protected $fillable = [
        'install_id',
        'platform',
        'app_version',
        'user_id',
        'source',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
