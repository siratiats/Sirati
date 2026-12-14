<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VaultFile extends Model
{
    protected $fillable = [
        'user_id',
        'folder_id',
        'display_name',
        'original_filename',
        'disk',
        'storage_path',
        'mime_type',
        'extension',
        'size_bytes',
        'sha256',
        'source',
        'idempotency_key',
    ];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function folder(): BelongsTo
    {
        return $this->belongsTo(VaultFolder::class, 'folder_id');
    }
}
