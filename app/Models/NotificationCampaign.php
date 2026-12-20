<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class NotificationCampaign extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    public const STATUS_COMPLETED = 'completed';

    public const DEEP_LINK_TYPES = ['jobs', 'improve_cv', 'ats_scan', 'home', 'notifications'];

    protected $attributes = [
        'status' => self::STATUS_DRAFT,
    ];

    protected $fillable = [
        'title',
        'body',
        'title_ar',
        'title_en',
        'body_ar',
        'body_en',
        'type',
        'action_type',
        'action_url',
        'audience',
        'target_city',
        'target_language',
        'target_segment',
        'deep_link_type',
        'deep_link_payload',
        'urgent_bypass_quiet_hours',
        'sent_by',
        'recipients_queued',
        'delivered',
        'failed',
        'chunks_total',
        'chunks_completed',
        'sent_count',
        'skipped_count',
        'opened_count',
        'status',
        'scheduled_at',
        'sent_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'deep_link_payload' => 'array',
            'urgent_bypass_quiet_hours' => 'boolean',
            'recipients_queued' => 'integer',
            'delivered' => 'integer',
            'failed' => 'integer',
            'chunks_total' => 'integer',
            'chunks_completed' => 'integer',
            'sent_count' => 'integer',
            'skipped_count' => 'integer',
            'opened_count' => 'integer',
            'scheduled_at' => 'datetime',
            'sent_at' => 'datetime',
            'created_by' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $campaign): void {
            if (! filled($campaign->title)) {
                $campaign->title = (string) ($campaign->title_ar ?: $campaign->title_en ?: 'Campaign');
            }
            if (! filled($campaign->body)) {
                $campaign->body = (string) ($campaign->body_ar ?: $campaign->body_en ?: '');
            }
        });
    }

    public function decisions(): HasMany
    {
        return $this->hasMany(NotificationDecision::class, 'campaign_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Resolve localized title & body for a recipient's language ('ar' or 'en').
     *
     * @return array{title: string, body: string}
     */
    public function copyForLanguage(string $language): array
    {
        $isEn = str_starts_with(strtolower(trim($language)), 'en');

        if ($isEn) {
            $title = filled($this->title_en) ? (string) $this->title_en : (string) ($this->title_ar ?: $this->title);
            $body = filled($this->body_en) ? (string) $this->body_en : (string) ($this->body_ar ?: $this->body);
        } else {
            $title = filled($this->title_ar) ? (string) $this->title_ar : (string) ($this->title_en ?: $this->title);
            $body = filled($this->body_ar) ? (string) $this->body_ar : (string) ($this->body_en ?: $this->body);
        }

        return ['title' => $title, 'body' => $body];
    }
}
