<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UnmappedCity extends Model
{
    protected $fillable = [
        'raw_value',
        'occurrences',
        'last_seen_at',
        'resolved_city_slug',
    ];

    protected function casts(): array
    {
        return [
            'occurrences' => 'integer',
            'last_seen_at' => 'datetime',
        ];
    }
}
