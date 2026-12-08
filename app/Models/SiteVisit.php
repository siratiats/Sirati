<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SiteVisit extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'path',
        'locale',
        'device_type',
        'referrer_host',
        'visitor_hash',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }
}
