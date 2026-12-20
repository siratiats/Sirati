<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\DispatchNotificationCampaignJob;
use App\Jobs\SendPlannedNotificationJob;
use App\Models\MobileNotification;
use App\Models\NotificationCampaign;
use App\Models\NotificationDecision;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Models\UserFcmToken;
use App\Services\FirebaseNotificationService;
use App\Services\Notifications\NotificationCampaignService;
use App\Services\Notifications\NotificationPreferenceService;
use App\Services\Notifications\NotificationTemplateService;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Messaging\MessageTarget;
use Kreait\Firebase\Messaging\MulticastSendReport;
use Kreait\Firebase\Messaging\SendReport;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class CityCampaignHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function makeAdmin(): User
    {
        $admin = User::factory()->create([
            'email' => 'admin@siratie.com',
            'email_verified_at' => now(),
        ]);
        config(['services.admin.emails' => ['admin@siratie.com']]);

        return $admin;
    }

    private function makeReachableUser(array $attrs = [], ?string $token = null, bool $withPreference = true): User
    {
        $user = User::factory()->create(array_merge([
            'email_verified_at' => now(),
        ], $attrs));

        UserFcmToken::create([
            'user_id' => $user->id,
            'token' => $token ?? 'fcm_token_'.$user->id.'_'.uniqid('', true),
            'platform' => 'android',
            'is_active' => true,
            'last_seen_at' => now(),
        ]);

        if ($withPreference) {
            NotificationPreference::create([
                'user_id' => $user->id,
                'enabled' => true,
                'language' => 'ar',
                'timezone_offset_minutes' => 180,
                // Anchored before daytimeNow() so the suite does not depend on the wall clock.
                'last_active_at' => $this->daytimeNow()->subDays(2),
            ]);
        }

        return $user;
    }

    private function daytimeNow(): Carbon
    {
        return Carbon::parse('2026-12-17 10:00:00', 'UTC');
    }

    /**
     * C16: Omitting optional `type` (or passing null/empty) defaults cleanly to `'info'`
     * without throwing Undefined array key "type" on both unified and legacy paths.
     */
    public function test_c16_send_defaults_omitted_or_blank_type_on_unified_and_legacy_paths(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        $this->makeReachableUser(['city_code' => 'riyadh']);

        // 1) Unified path without `type` or `deep_link_type`
        $resUnified = $this->actingAs($admin)->post('/admin/notifications/send', [
            'audience' => 'all',
            'target_city' => 'riyadh',
            'title_ar' => 'عنوان الحملة',
            'body_ar' => 'محتوى الحملة',
        ]);
        $resUnified->assertRedirect(route('admin.notifications.index'));

        $unifiedCampaign = NotificationCampaign::latest('id')->firstOrFail();
        $this->assertSame('info', $unifiedCampaign->type);
        $this->assertSame('jobs', $unifiedCampaign->deep_link_type);

        // 2) Legacy path without `type`
        $resLegacy = $this->actingAs($admin)->post('/admin/notifications/send', [
            'audience' => 'all',
            'title_ar' => 'عنوان عام',
            'body_ar' => 'محتوى عام',
        ]);
        $resLegacy->assertRedirect(route('admin.notifications.index'));

        $legacyCampaign = NotificationCampaign::latest('id')->firstOrFail();
        $this->assertSame('info', $legacyCampaign->type);

        // 3) Explicit type is preserved
        $resExplicit = $this->actingAs($admin)->post('/admin/notifications/send', [
            'audience' => 'all',
            'type' => 'promo',
            'title_ar' => 'عرض خاص',
            'body_ar' => 'تفاصيل',
        ]);
        $resExplicit->assertRedirect(route('admin.notifications.index'));
        $this->assertSame('promo', NotificationCampaign::latest('id')->firstOrFail()->type);
    }

    /**
     * C17: Explicit action_type='url' with non-empty action_url takes precedence over
     * default deep_link_type; otherwise deep_link_type resolves normally.
     */
    public function test_c17_resolve_action_honors_explicit_url_ahead_of_deep_link_type(): void
    {
        $user = $this->makeReachableUser(['city_code' => 'riyadh']);

        $urlCampaign = NotificationCampaign::create([
            'title' => 'External Offer',
            'body' => 'Check details',
            'target_city' => 'riyadh',
            'deep_link_type' => 'jobs',
            'action_type' => 'url',
            'action_url' => 'https://siratie.com/offer',
            'status' => NotificationCampaign::STATUS_QUEUED,
        ]);

        $captured = [];
        $firebaseMock = Mockery::mock(FirebaseNotificationService::class);
        $firebaseMock->shouldReceive('createAndSendToUser')
            ->once()
            ->andReturnUsing(function ($u, $title, $body, $type, $actionType, $actionUrl) use (&$captured) {
                $captured = [$actionType, $actionUrl];

                return ['successes' => 1, 'failures' => 0, 'notification_id' => null];
            });
        $this->app->instance(FirebaseNotificationService::class, $firebaseMock);

        app(NotificationCampaignService::class)->processCampaign($urlCampaign, $this->daytimeNow());

        $this->assertSame(['url', 'https://siratie.com/offer'], $captured);

        // Fallback to deep_link_type when action_type is not url or action_url is empty
        $user2 = $this->makeReachableUser(['city_code' => 'jeddah']);
        $screenCampaign = NotificationCampaign::create([
            'title' => 'Jeddah Jobs',
            'body' => 'Fresh openings',
            'target_city' => 'jeddah',
            'deep_link_type' => 'jobs',
            'action_type' => 'url',
            'action_url' => '   ',
            'status' => NotificationCampaign::STATUS_QUEUED,
        ]);

        $captured2 = [];
        $firebaseMock2 = Mockery::mock(FirebaseNotificationService::class);
        $firebaseMock2->shouldReceive('createAndSendToUser')
            ->once()
            ->andReturnUsing(function ($u, $title, $body, $type, $actionType, $actionUrl) use (&$captured2) {
                $captured2 = [$actionType, $actionUrl];

                return ['successes' => 1, 'failures' => 0, 'notification_id' => null];
            });
        $this->app->instance(FirebaseNotificationService::class, $firebaseMock2);

        app(NotificationCampaignService::class)->processCampaign($screenCampaign, $this->daytimeNow());

        $this->assertSame(['screen', 'jobs?city=jeddah'], $captured2);
    }

    /**
     * C18: (a) index() detects both stalled 'queued' and 'sending' campaigns;
     * (b) recipientCount() normalizes target_city and excludes unverified users,
     * aligning with NotificationCampaignService::estimateAudienceCount().
     */
    public function test_c18_stalled_detects_queued_and_sending_and_recipient_count_matches_campaign_service(): void
    {
        $admin = $this->makeAdmin();

        $stalledQueued = NotificationCampaign::create([
            'title' => 'Stalled Queued',
            'body' => 'Body',
            'status' => NotificationCampaign::STATUS_QUEUED,
            'chunks_completed' => 0,
            'sent_count' => 0,
        ]);
        NotificationCampaign::whereKey($stalledQueued->id)->update(['created_at' => now()->subMinutes(10)]);

        $stalledSending = NotificationCampaign::create([
            'title' => 'Stalled Sending',
            'body' => 'Body',
            'status' => NotificationCampaign::STATUS_SENDING,
            'chunks_completed' => 0,
            'sent_count' => 0,
        ]);
        NotificationCampaign::whereKey($stalledSending->id)->update(['created_at' => now()->subMinutes(10)]);

        $freshQueued = NotificationCampaign::create([
            'title' => 'Fresh Queued',
            'body' => 'Body',
            'status' => NotificationCampaign::STATUS_QUEUED,
            'chunks_completed' => 0,
            'sent_count' => 0,
        ]);

        $indexRes = $this->actingAs($admin)->get('/admin/notifications');
        $indexRes->assertOk();
        $stalledIds = $indexRes->viewData('stalledCampaigns')->pluck('id')->all();

        $this->assertContains($stalledQueued->id, $stalledIds);
        $this->assertContains($stalledSending->id, $stalledIds);
        $this->assertNotContains($freshQueued->id, $stalledIds);

        // Audience alignment: unverified user excluded, Arabic city normalized
        $unverified = $this->makeReachableUser(['email_verified_at' => null, 'city_code' => 'riyadh']);
        $verified = $this->makeReachableUser(['email_verified_at' => now(), 'city_code' => 'riyadh']);

        $expectedUnified = app(NotificationCampaignService::class)->estimateAudienceCount(targetCity: 'riyadh');
        $this->assertSame(1, $expectedUnified);

        foreach (['riyadh', 'Riyadh', 'الرياض'] as $rawCity) {
            $res = $this->actingAs($admin)->postJson('/admin/notifications/count', [
                'audience' => 'all',
                'target_city' => $rawCity,
            ]);
            $res->assertOk();
            $this->assertSame($expectedUnified, $res->json('count'), "Count mismatch for city input '{$rawCity}'");
        }

        // Legacy email-targeted preview also respects email_verified_at and Arabic city normalization
        $legacyRes = $this->actingAs($admin)->postJson('/admin/notifications/count', [
            'audience' => 'emails',
            'emails' => $unverified->email.','.$verified->email,
            'target_city' => 'الرياض',
        ]);
        $legacyRes->assertOk();
        $this->assertSame(1, $legacyRes->json('count'));
    }

    /**
     * C19: DispatchNotificationCampaignJob timeout < worker_timeout & retry_after,
     * failed() marks campaign failed/partial, chunk counters flush incrementally,
     * and UniqueConstraintViolationException on decision creation is safely skipped.
     */
    public function test_c19_campaign_job_timeout_failed_handler_chunk_flush_and_unique_violation(): void
    {
        $job = new DispatchNotificationCampaignJob(1);
        $this->assertSame(150, $job->timeout);
        $this->assertLessThan((int) config('queue.worker_timeout', 180), $job->timeout);
        $this->assertLessThan((int) config('queue.connections.database.retry_after', 240), $job->timeout);

        // failed() marks 0-sent campaign as 'failed' and >0-sent campaign as 'partial'
        $zeroCampaign = NotificationCampaign::create([
            'title' => 'Zero Sent',
            'body' => 'Body',
            'status' => NotificationCampaign::STATUS_SENDING,
            'sent_count' => 0,
            'delivered' => 0,
        ]);
        (new DispatchNotificationCampaignJob($zeroCampaign->id))->failed(new RuntimeException('boom'));
        $this->assertSame('failed', $zeroCampaign->fresh()->status);

        $partialCampaign = NotificationCampaign::create([
            'title' => 'Partial Sent',
            'body' => 'Body',
            'status' => NotificationCampaign::STATUS_SENDING,
            'sent_count' => 3,
            'delivered' => 3,
        ]);
        (new DispatchNotificationCampaignJob($partialCampaign->id))->failed(new RuntimeException('timeout'));
        $this->assertSame('partial', $partialCampaign->fresh()->status);

        // Mid-loop crash still flushes already-processed progress via finally block
        $user1 = $this->makeReachableUser(['city_code' => 'dammam']);
        $user2 = $this->makeReachableUser(['city_code' => 'dammam']);

        $crashCampaign = NotificationCampaign::create([
            'title' => 'Mid-loop Crash',
            'body' => 'Body',
            'target_city' => 'dammam',
            'deep_link_type' => 'jobs',
            'status' => NotificationCampaign::STATUS_QUEUED,
        ]);

        $firebaseMock = Mockery::mock(FirebaseNotificationService::class);
        $firebaseMock->shouldReceive('createAndSendToUser')
            ->once()
            ->andReturn(['successes' => 1, 'failures' => 0, 'notification_id' => null]);
        $this->app->instance(FirebaseNotificationService::class, $firebaseMock);

        NotificationDecision::creating(function (NotificationDecision $d) use ($user2) {
            if ($d->user_id === $user2->id) {
                throw new RuntimeException('Simulated mid-loop DB error');
            }
        });

        try {
            app(NotificationCampaignService::class)->processCampaign($crashCampaign, $this->daytimeNow());
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException) {
        } finally {
            NotificationDecision::flushEventListeners();
        }

        $crashCampaign->refresh();
        $this->assertSame(1, $crashCampaign->sent_count, 'sent_count should be flushed before abort');
        $this->assertSame(1, $crashCampaign->delivered);

        // UniqueConstraintViolationException on create() skips the duplicate user without aborting the loop
        $user3 = $this->makeReachableUser(['city_code' => 'abha']);
        $user4 = $this->makeReachableUser(['city_code' => 'abha']);

        $raceCampaign = NotificationCampaign::create([
            'title' => 'Unique Race',
            'body' => 'Body',
            'target_city' => 'abha',
            'deep_link_type' => 'jobs',
            'status' => NotificationCampaign::STATUS_QUEUED,
        ]);

        $firebaseMock2 = Mockery::mock(FirebaseNotificationService::class);
        $firebaseMock2->shouldReceive('createAndSendToUser')
            ->once()
            ->withArgs(fn (User $u) => $u->id === $user4->id)
            ->andReturn(['successes' => 1, 'failures' => 0, 'notification_id' => null]);
        $this->app->instance(FirebaseNotificationService::class, $firebaseMock2);

        NotificationDecision::creating(function (NotificationDecision $d) use ($user3) {
            if ($d->user_id === $user3->id) {
                throw new UniqueConstraintViolationException(
                    'sqlite',
                    'insert into notification_decisions',
                    [],
                    new RuntimeException('UNIQUE constraint failed'),
                );
            }
        });

        try {
            $result = app(NotificationCampaignService::class)->processCampaign($raceCampaign, $this->daytimeNow());
        } finally {
            NotificationDecision::flushEventListeners();
        }

        $raceCampaign->refresh();
        $this->assertSame(['sent' => 1, 'skipped' => 1], $result);
        $this->assertSame(NotificationCampaign::STATUS_SENT, $raceCampaign->status);
        $this->assertSame(1, $raceCampaign->sent_count);
        $this->assertSame(1, $raceCampaign->skipped_count);
    }

    /**
     * C20: Atomic opened_count increments, no failed->opened/converted transitions,
     * backoff only resets when an unread notification or unopened decision transitions,
     * and fallback reportConversion() is bounded to the last 7 days.
     */
    public function test_c20_engagement_atomic_counts_backoff_guards_and_conversion_window(): void
    {
        $user = $this->makeReachableUser(withPreference: false);
        $pref = NotificationPreference::create([
            'user_id' => $user->id,
            'enabled' => true,
            'consecutive_unopened' => 8,
            'backoff_level' => 2,
        ]);

        // 1) markOpened on already-read notification with 0 unopened decisions does NOT reset backoff
        $readNotif = MobileNotification::create([
            'user_id' => $user->id,
            'type' => 'info',
            'title' => 'Old',
            'body' => 'Body',
            'read_at' => now()->subDays(2),
        ]);
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/mobile/notifications/{$readNotif->id}/opened")
            ->assertOk();
        $pref->refresh();
        $this->assertSame(8, $pref->consecutive_unopened);
        $this->assertSame(2, $pref->backoff_level);

        // 2) reportActivity with nonexistent decision_id does NOT reset backoff
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/mobile/activity', ['decision_id' => 999999])
            ->assertOk();
        $pref->refresh();
        $this->assertSame(8, $pref->consecutive_unopened);
        $this->assertSame(2, $pref->backoff_level);

        // 3) reportConversion with 0 matching decisions does NOT reset backoff
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/mobile/conversions', ['conversion_type' => 'job_viewed'])
            ->assertOk();
        $pref->refresh();
        $this->assertSame(8, $pref->consecutive_unopened);
        $this->assertSame(2, $pref->backoff_level);

        // 4) Fallback reportConversion ignores decisions older than 7 days
        $campaign = NotificationCampaign::create([
            'title' => 'Campaign',
            'body' => 'Body',
            'status' => NotificationCampaign::STATUS_SENT,
            'opened_count' => 0,
        ]);
        $oldDecision = NotificationDecision::create([
            'user_id' => $user->id,
            'campaign_id' => $campaign->id,
            'source' => NotificationDecision::SOURCE_CAMPAIGN,
            'rule_key' => 'campaign',
            'template_key' => 'campaign',
            'idempotency_key' => 'c20_old_'.$user->id,
            'status' => 'accepted',
            'accepted_at' => now()->subDays(10),
        ]);
        NotificationDecision::whereKey($oldDecision->id)->update(['created_at' => now()->subDays(10)]);

        $oldConvRes = $this->actingAs($user, 'sanctum')
            ->postJson('/api/mobile/conversions', ['conversion_type' => 'job_viewed'])
            ->assertOk();
        $this->assertNull($oldConvRes->json('data.decision_id'));
        $this->assertSame('accepted', $oldDecision->fresh()->status);
        $this->assertSame(0, $campaign->fresh()->opened_count);
        $this->assertSame(8, $pref->fresh()->consecutive_unopened);

        // 5) Failed decision is never transitioned to opened or converted
        $failedDecision = NotificationDecision::create([
            'user_id' => $user->id,
            'campaign_id' => $campaign->id,
            'source' => NotificationDecision::SOURCE_CAMPAIGN,
            'rule_key' => 'campaign',
            'template_key' => 'campaign',
            'idempotency_key' => 'c20_failed_'.$user->id,
            'status' => 'failed',
            'failed_at' => now(),
        ]);
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/mobile/activity', ['decision_id' => $failedDecision->id])
            ->assertOk();
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/mobile/conversions', [
                'conversion_type' => 'job_viewed',
                'decision_id' => $failedDecision->id,
            ])
            ->assertOk();
        $this->assertSame('failed', $failedDecision->fresh()->status);
        $this->assertSame(0, $campaign->fresh()->opened_count);
        $this->assertSame(8, $pref->fresh()->consecutive_unopened);

        // 6) Valid recent accepted decision: opening twice increments opened_count exactly once and resets backoff
        $recentNotif = MobileNotification::create([
            'user_id' => $user->id,
            'type' => 'info',
            'title' => 'New',
            'body' => 'Body',
        ]);
        $recentDecision = NotificationDecision::create([
            'user_id' => $user->id,
            'campaign_id' => $campaign->id,
            'mobile_notification_id' => $recentNotif->id,
            'source' => NotificationDecision::SOURCE_CAMPAIGN,
            'rule_key' => 'campaign',
            'template_key' => 'campaign',
            'idempotency_key' => 'c20_recent_'.$user->id,
            'status' => 'accepted',
            'accepted_at' => now(),
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/mobile/notifications/{$recentNotif->id}/opened")
            ->assertOk();
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/mobile/notifications/{$recentNotif->id}/opened")
            ->assertOk();

        $this->assertSame('opened', $recentDecision->fresh()->status);
        $this->assertSame(1, $campaign->fresh()->opened_count);
        $this->assertSame(0, $pref->fresh()->consecutive_unopened);

        // Converting an already-opened recent decision does not double-increment opened_count
        $convRes = $this->actingAs($user, 'sanctum')
            ->postJson('/api/mobile/conversions', ['conversion_type' => 'job_viewed'])
            ->assertOk();
        $this->assertSame($recentDecision->id, $convRes->json('data.decision_id'));
        $this->assertSame('converted', $recentDecision->fresh()->status);
        $this->assertSame(1, $campaign->fresh()->opened_count);
    }

    /**
     * C21: Strict 24h HH:MM validation rejects invalid times and accepts valid boundaries;
     * deactivateInvalidTokens() does not bump last_seen_at; toggling enabled re-activates
     * valid tokens without resurrecting FCM-invalidated dead tokens.
     */
    public function test_c21_strict_time_validation_and_invalid_tokens_never_resurrected(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);

        foreach (['99:99', '24:00', '23:60', '9:00', '12:5', 'ab:cd'] as $badTime) {
            $this->actingAs($user, 'sanctum')
                ->putJson('/api/mobile/notification-preferences', ['preferred_time' => $badTime])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['preferred_time']);
        }

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/mobile/notification-preferences', [
                'preferred_time' => '00:00',
                'quiet_hours_start' => '23:59',
                'quiet_hours_end' => '07:30',
            ])
            ->assertOk();

        $validPhone = UserFcmToken::create([
            'user_id' => $user->id,
            'token' => 'valid_phone_token',
            'platform' => 'android',
            'is_active' => true,
            'last_seen_at' => now()->subHours(2),
        ]);
        $validTablet = UserFcmToken::create([
            'user_id' => $user->id,
            'token' => 'valid_tablet_token',
            'platform' => 'ios',
            'is_active' => true,
            'last_seen_at' => now()->subHour(),
        ]);
        $deadToken = UserFcmToken::create([
            'user_id' => $user->id,
            'token' => 'dead_invalid_token',
            'platform' => 'android',
            'is_active' => true,
            'last_seen_at' => now()->subDays(10),
        ]);

        $report = MulticastSendReport::withItems([
            SendReport::failure(
                MessageTarget::with(MessageTarget::TOKEN, 'dead_invalid_token'),
                new NotFound('Requested entity was not found.'),
            ),
        ]);
        $messagingMock = Mockery::mock(Messaging::class);
        $messagingMock->shouldReceive('sendMulticast')->once()->andReturn($report);

        (new FirebaseNotificationService($messagingMock))->sendToTokens(['dead_invalid_token'], 'T', 'B');

        $deadToken->refresh();
        $this->assertFalse($deadToken->is_active);
        $this->assertNull($deadToken->last_seen_at);

        // Toggle notifications off then back on
        $this->actingAs($user, 'sanctum')
            ->putJson('/api/mobile/notification-preferences', ['enabled' => false])
            ->assertOk();
        $this->actingAs($user, 'sanctum')
            ->putJson('/api/mobile/notification-preferences', ['enabled' => true])
            ->assertOk();

        $this->assertFalse($deadToken->fresh()->is_active, 'Invalidated token must never be resurrected');
        $this->assertTrue($validPhone->fresh()->is_active, 'Valid phone token should be re-activated');
        $this->assertTrue($validTablet->fresh()->is_active, 'Valid tablet token should be re-activated');
    }

    /**
     * C22: Both SendPlannedNotificationJob and NotificationCampaignService isolate recordPushSent(),
     * guard 'accepted' against clobbering fast-tap 'opened', and clean up MobileNotification on failure.
     */
    public function test_c22_planned_job_and_campaign_service_protect_status_and_clean_up_failed_inbox(): void
    {
        // (1) SendPlannedNotificationJob: recordPushSent exception does not flip 'accepted' to 'failed'
        $userA = $this->makeReachableUser();
        $decisionA = NotificationDecision::create([
            'user_id' => $userA->id,
            'source' => NotificationDecision::SOURCE_PLANNER,
            'rule_key' => 'city_daily_digest',
            'template_key' => 'city_daily_digest',
            'context' => ['type' => 'info', 'action_type' => 'screen', 'action_url' => 'jobs', 'language' => 'ar'],
            'idempotency_key' => 'c22_planned_pref_'.$userA->id,
            'status' => 'queued',
        ]);

        $firebaseA = Mockery::mock(FirebaseNotificationService::class);
        $firebaseA->shouldReceive('sendToUser')->once()->andReturn(['successes' => 1, 'failures' => 0]);

        $prefMockA = Mockery::mock(NotificationPreferenceService::class);
        $prefMockA->shouldReceive('recordPushSent')->once()->andThrow(new RuntimeException('DB hiccup'));
        $this->app->instance(NotificationPreferenceService::class, $prefMockA);

        (new SendPlannedNotificationJob($decisionA->id))->handle(
            $firebaseA,
            app(NotificationTemplateService::class),
        );

        $this->assertSame('accepted', $decisionA->fresh()->status);
        $this->app->forgetInstance(NotificationPreferenceService::class);

        // (2) SendPlannedNotificationJob: fast-tap 'opened' is never clobbered back to 'accepted'
        $userB = $this->makeReachableUser();
        $decisionB = NotificationDecision::create([
            'user_id' => $userB->id,
            'source' => NotificationDecision::SOURCE_PLANNER,
            'rule_key' => 'city_daily_digest',
            'template_key' => 'city_daily_digest',
            'context' => ['type' => 'info', 'action_type' => 'screen', 'action_url' => 'jobs', 'language' => 'ar'],
            'idempotency_key' => 'c22_planned_fasttap_'.$userB->id,
            'status' => 'queued',
        ]);

        $firebaseB = Mockery::mock(FirebaseNotificationService::class);
        $firebaseB->shouldReceive('sendToUser')
            ->once()
            ->andReturnUsing(function () use ($decisionB) {
                NotificationDecision::whereKey($decisionB->id)->update([
                    'status' => 'opened',
                    'opened_at' => now(),
                ]);

                return ['successes' => 1, 'failures' => 0];
            });

        (new SendPlannedNotificationJob($decisionB->id))->handle(
            $firebaseB,
            app(NotificationTemplateService::class),
        );

        $this->assertSame('opened', $decisionB->fresh()->status);

        // (3) SendPlannedNotificationJob: failed delivery (0 successes) deletes orphaned MobileNotification
        $userC = $this->makeReachableUser();
        $decisionC = NotificationDecision::create([
            'user_id' => $userC->id,
            'source' => NotificationDecision::SOURCE_PLANNER,
            'rule_key' => 'city_daily_digest',
            'template_key' => 'city_daily_digest',
            'context' => ['type' => 'info', 'action_type' => 'screen', 'action_url' => 'jobs', 'language' => 'ar'],
            'idempotency_key' => 'c22_planned_fail_'.$userC->id,
            'status' => 'queued',
        ]);

        $firebaseC = Mockery::mock(FirebaseNotificationService::class);
        $firebaseC->shouldReceive('sendToUser')->once()->andReturn(['successes' => 0, 'failures' => 1]);

        (new SendPlannedNotificationJob($decisionC->id))->handle(
            $firebaseC,
            app(NotificationTemplateService::class),
        );

        $this->assertSame('failed', $decisionC->fresh()->status);
        $this->assertNull($decisionC->fresh()->mobile_notification_id);
        $this->assertSame(0, MobileNotification::where('user_id', $userC->id)->count());

        // (4) NotificationCampaignService: failed FCM push cleans up MobileNotification
        $userD = $this->makeReachableUser(['city_code' => 'jeddah']);
        $campaignD = NotificationCampaign::create([
            'title' => 'Failed Campaign',
            'body' => 'Body',
            'target_city' => 'jeddah',
            'deep_link_type' => 'jobs',
            'status' => NotificationCampaign::STATUS_QUEUED,
        ]);

        $reportFail = MulticastSendReport::withItems([
            SendReport::failure(
                MessageTarget::with(MessageTarget::TOKEN, $userD->fcmTokens()->first()->token),
                new NotFound('Not found'),
            ),
        ]);
        $messagingFail = Mockery::mock(Messaging::class);
        $messagingFail->shouldReceive('sendMulticast')->once()->andReturn($reportFail);
        $this->app->instance(FirebaseNotificationService::class, new FirebaseNotificationService($messagingFail));

        app(NotificationCampaignService::class)->processCampaign($campaignD, $this->daytimeNow());

        $this->assertSame(0, $campaignD->fresh()->sent_count);
        $this->assertSame(0, MobileNotification::where('user_id', $userD->id)->count());
        $failedCampaignDecision = NotificationDecision::where('campaign_id', $campaignD->id)->firstOrFail();
        $this->assertSame('failed', $failedCampaignDecision->status);
        $this->assertNull($failedCampaignDecision->mobile_notification_id);

        // (5) NotificationCampaignService: fast-tap 'opened' preserved & recordPushSent failure isolated
        $userE = $this->makeReachableUser(['city_code' => 'makkah']);
        $campaignE = NotificationCampaign::create([
            'title' => 'Fast Tap Campaign',
            'body' => 'Body',
            'target_city' => 'makkah',
            'deep_link_type' => 'jobs',
            'status' => NotificationCampaign::STATUS_QUEUED,
        ]);

        $firebaseE = Mockery::mock(FirebaseNotificationService::class);
        $firebaseE->shouldReceive('createAndSendToUser')
            ->once()
            ->andReturnUsing(function () use ($campaignE) {
                NotificationDecision::where('campaign_id', $campaignE->id)->update([
                    'status' => 'opened',
                    'opened_at' => now(),
                ]);

                return ['successes' => 1, 'failures' => 0, 'notification_id' => null];
            });
        $this->app->instance(FirebaseNotificationService::class, $firebaseE);

        $prefServicePartial = Mockery::mock(NotificationPreferenceService::class)->makePartial();
        $prefServicePartial->shouldReceive('recordPushSent')->once()->andThrow(new RuntimeException('DB hiccup'));
        $this->app->instance(NotificationPreferenceService::class, $prefServicePartial);

        app(NotificationCampaignService::class)->processCampaign($campaignE, $this->daytimeNow());

        $decisionE = NotificationDecision::where('campaign_id', $campaignE->id)->firstOrFail();
        $this->assertSame('opened', $decisionE->status);
        $this->assertSame(1, $campaignE->fresh()->sent_count);
    }
}
