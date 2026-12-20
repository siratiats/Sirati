<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NotificationDecision extends Model
{
    public const ACTIVE_STATUSES = ['queued', 'accepted', 'opened', 'converted'];

    public const SOURCE_PLANNER = 'planner';

    public const SOURCE_CAMPAIGN = 'campaign';

    public const SOURCE_SMART_JOB_ALERT = 'smart_job_alert';

    protected $fillable = [
        'user_id',
        'mobile_notification_id',
        'campaign_id',
        'source',
        'rule_key',
        'template_key',
        'context',
        'idempotency_key',
        'scheduled_for',
        'status',
        'skip_reason',
        'queued_at',
        'accepted_at',
        'failed_at',
        'opened_at',
        'converted_at',
        'conversion_type',
    ];

    protected function casts(): array
    {
        return [
            'campaign_id' => 'integer',
            'context' => 'array',
            'scheduled_for' => 'datetime',
            'queued_at' => 'datetime',
            'accepted_at' => 'datetime',
            'failed_at' => 'datetime',
            'opened_at' => 'datetime',
            'converted_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function mobileNotification(): BelongsTo
    {
        return $this->belongsTo(MobileNotification::class);
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(NotificationCampaign::class, 'campaign_id');
    }
}
