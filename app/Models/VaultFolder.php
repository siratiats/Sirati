<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VaultFolder extends Model
{
    public const ALLOWED_ICONS = [
        'folder',
        'certificate',
        'graduation',
        'briefcase',
        'id_card',
        'trophy',
        'document',
        'star',
        'layers',
    ];

    public const ALLOWED_COLORS = [
        'teal',
        'green',
        'blue',
        'purple',
        'amber',
        'rose',
        'slate',
    ];

    protected $fillable = [
        'user_id',
        'name',
        'icon',
        'color',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function files(): HasMany
    {
        return $this->hasMany(VaultFile::class, 'folder_id');
    }
}
