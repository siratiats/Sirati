<?php

namespace Tests\Feature;

use App\Jobs\SendPlannedNotificationJob;
use App\Jobs\SendPushNotificationJob;
use App\Models\CvAnalysis;
use App\Models\GeneratedCv;
use App\Models\JobNews;
use App\Models\JobTitle;
use App\Models\MobileNotification;
use App\Models\NotificationCampaign;
use App\Models\NotificationDecision;
use App\Models\User;
use App\Models\UserFcmToken;
use App\Services\FirebaseNotificationService;
use App\Services\I18n\ServerText;
use App\Services\Notifications\CityInferenceService;
use App\Services\Notifications\DailyNotificationCandidateService;
use App\Services\Notifications\DailyNotificationPlanner;
use App\Services\Notifications\NotificationCampaignService;
use App\Services\Notifications\NotificationPolicyService;
use App\Services\Notifications\NotificationPreferenceService;
use App\Services\Notifications\NotificationTemplateService;
use App\Services\Notifications\SmartJobAlertService;
use App\Support\DailyNotificationCandidate;
use Carbon\Carbon;
use Database\Seeders\SaudiCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class CityNotificationEngineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SaudiCitySeeder::class);

        config([
            'smart_notifications.enabled' => true,
            'smart_notifications.recent_activity_hours' => 3,
            'smart_notifications.minimum_gap_hours' => 24,
            'smart_notifications.delivery_window_minutes' => 120,
            'smart_notifications.default_preferred_time' => '18:00',
            'smart_notifications.default_quiet_hours_start' => '22:00',
            'smart_notifications.default_quiet_hours_end' => '08:00',
            'smart_notifications.city_digest_min_jobs' => 5,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_city_digest_enforces_value_gate_and_title_by_city_match(): void
    {
        $title = JobTitle::query()->create([
            'slug' => 'software-engineer',
            'name_ar' => 'مهندس برمجيات',
            'name_en' => 'Software Engineer',
            'category' => 'software',
            'is_active' => true,
        ]);

        $user = $this->verifiedUserWithToken(['job_title_id' => $title->id]);
        app(NotificationPreferenceService::class)->update($user, [
            'preferred_city' => 'riyadh',
            'city_digest_enabled' => true,
        ]);

        // 4 unrelated jobs in Riyadh -> below value gate of 5, no title match -> null.
        for ($i = 0; $i < 4; $i++) {
            $this->makeJob(['title' => "General Clerk {$i}", 'city' => 'riyadh', 'category' => 'administration']);
        }

        $candidates = app(DailyNotificationCandidateService::class);
        $candidates->flushLookupCaches();
        $this->assertNull($candidates->cityDailyDigest($user->refresh()));

        // Adding a 5th generic job satisfies the >= 5 value gate.
        $this->makeJob(['title' => 'General Clerk 5', 'city' => 'riyadh', 'category' => 'administration']);
        $candidates->flushLookupCaches();

        $digest = $candidates->cityDailyDigest($user->refresh());
        $this->assertNotNull($digest);
        $this->assertSame('city_daily_digest', $digest->ruleKey);
        $this->assertSame('jobs', $digest->type);
        $this->assertSame('jobs?city=riyadh', $digest->actionUrl);
        $this->assertSame('city', $digest->context['scope']);
        $this->assertSame('riyadh', $digest->context['city']);
        $this->assertSame(5, $digest->context['count']);

        // Now clear jobs and test Title × City: even 1 matching job passes the value gate.
        JobNews::query()->delete();
        $this->makeJob([
            'title' => 'Senior Laravel Engineer',
            'city' => 'riyadh',
            'job_title_id' => $title->id,
            'category' => 'software',
        ]);
        $candidates->flushLookupCaches();

        $titleDigest = $candidates->cityDailyDigest($user->refresh());
        $this->assertNotNull($titleDigest);
        $this->assertSame('city', $titleDigest->context['scope']);
        $this->assertSame(1, $titleDigest->context['title_match_count']);
        $this->assertSame('مهندس برمجيات', $titleDigest->context['role_ar']);
    }

    public function test_city_digest_fallback_ladder_metro_region_remote_and_national_with_honest_copy(): void
    {
        $title = JobTitle::query()->create([
            'slug' => 'data-analyst',
            'name_ar' => 'محلل بيانات',
            'name_en' => 'Data Analyst',
            'category' => 'data',
            'is_active' => true,
        ]);

        $user = $this->verifiedUserWithToken(['job_title_id' => $title->id]);
        app(NotificationPreferenceService::class)->update($user, [
            'preferred_city' => 'khobar',
            'city_digest_enabled' => true,
        ]);

        $candidates = app(DailyNotificationCandidateService::class);
        $templates = app(NotificationTemplateService::class);

        // 1. Metro fallback: 0 jobs in Khobar, 5 jobs in Dammam (eastern_metro sibling).
        for ($i = 0; $i < 5; $i++) {
            $this->makeJob(['title' => "Operations Coordinator {$i}", 'city' => 'dammam', 'category' => 'administration']);
        }
        $candidates->flushLookupCaches();
        $metroDigest = $candidates->cityDailyDigest($user->refresh());
        $this->assertNotNull($metroDigest);
        $this->assertSame('metro', $metroDigest->context['scope']);
        $this->assertSame('dammam', $metroDigest->context['city']);
        $this->assertSame('khobar', $metroDigest->context['preferred_city']);
        $this->assertSame('jobs?city=dammam', $metroDigest->actionUrl);

        // 2. Remote fallback: 0 jobs in Eastern Province, 5 remote jobs.
        JobNews::query()->delete();
        for ($i = 0; $i < 5; $i++) {
            $this->makeJob(['title' => "Remote Support {$i}", 'city' => null, 'is_remote' => true, 'category' => 'administration']);
        }
        $candidates->flushLookupCaches();
        $remoteDigest = $candidates->cityDailyDigest($user->refresh());
        $this->assertNotNull($remoteDigest);
        $this->assertSame('remote', $remoteDigest->context['scope']);
        $this->assertSame('remote', $remoteDigest->context['city']);
        $this->assertSame('jobs?city=remote', $remoteDigest->actionUrl);

        // Honest copy in both AR & EN must reference both the user's city and remote.
        $arCopy = $templates->render($remoteDigest, 'ar');
        $enCopy = $templates->render(new DailyNotificationCandidate(
            ruleKey: $remoteDigest->ruleKey,
            templateKey: $remoteDigest->templateKey,
            type: $remoteDigest->type,
            actionType: $remoteDigest->actionType,
            actionUrl: $remoteDigest->actionUrl,
            context: array_merge($remoteDigest->context, ['language' => 'en']),
        ), 'en');

        $this->assertStringContainsString('الخبر', $arCopy['body']);
        $this->assertStringContainsString('عن بُعد', $arCopy['body']);
        $this->assertStringContainsString('Khobar', $enCopy['body']);
        $this->assertStringContainsString('remote', strtolower($enCopy['body']));

        // 3. National title-match fallback: 0 local/remote jobs, 1 matching Data Analyst job in Riyadh.
        JobNews::query()->delete();
        $this->makeJob([
            'title' => 'Data Analyst Riyadh',
            'city' => 'riyadh',
            'job_title_id' => $title->id,
            'category' => 'data',
        ]);
        $candidates->flushLookupCaches();
        $nationalDigest = $candidates->cityDailyDigest($user->refresh());
        $this->assertNotNull($nationalDigest);
        $this->assertSame('national', $nationalDigest->context['scope']);
        $this->assertSame('jobs', $nationalDigest->actionUrl);
    }

    public function test_city_inference_resolves_from_profile_generated_cv_and_cv_analysis(): void
    {
        $inference = app(CityInferenceService::class);

        $userFromCode = User::factory()->create(['city_code' => 'jeddah']);
        $this->assertSame('jeddah', $inference->inferForUser($userFromCode));

        $userFromCv = User::factory()->create(['city_code' => null, 'location' => null]);
        GeneratedCv::query()->create([
            'user_id' => $userFromCv->id,
            'full_name' => 'Sara',
            'location' => 'الدمام، السعودية',
            'target_job_title' => 'Accountant',
            'language' => 'ar',
            'skills_input' => 'Accounting, IFRS',
            'experience_input' => 'Senior accountant experience.',
            'education_input' => 'BSc Accounting',
            'generated_markdown' => '# CV',
            'form_payload' => [],
            'ai_status' => 'not_configured',
            'score_total' => 80,
            'grade' => 'B',
        ]);
        $this->assertSame('dammam', $inference->inferForUser($userFromCv));

        $userFromAnalysis = User::factory()->create(['city_code' => null, 'location' => null]);
        CvAnalysis::query()->create([
            'user_id' => $userFromAnalysis->id,
            'target_job_title' => 'Engineer',
            'input_method' => 'paste',
            'resume_text' => "Ahmed Ali\nRiyadh, Saudi Arabia\nExperienced Software Engineer",
            'score_total' => 75,
            'grade' => 'B',
            'job_match' => 70,
            'criteria' => [],
            'strengths' => [],
            'weaknesses' => [],
            'keywords_found' => [],
            'keywords_missing' => [],
            'quick_wins' => [],
        ]);
        $this->assertSame('riyadh', $inference->inferForUser($userFromAnalysis));
    }

    public function test_engagement_tiers_backoff_and_reset_on_open(): void
    {
        $now = Carbon::parse('2026-12-17 15:00:00', 'UTC'); // 18:00 Riyadh (+180)
        Carbon::setTestNow($now);

        $policy = app(NotificationPolicyService::class);
        $prefService = app(NotificationPreferenceService::class);
        $user = $this->verifiedUserWithToken();

        // Active (<= 7d): tier cap 5, respects lower user max_per_week.
        $prefs = $prefService->update($user, [
            'max_per_week' => 6,
            'last_active_at' => $now->copy()->subDays(2),
            'consecutive_unopened' => 0,
        ]);
        $this->assertSame('active', $policy->engagementTier($prefs, $now));
        $this->assertSame(5, $policy->effectiveMaxPerWeek($prefs, $now));

        $prefs = $prefService->update($user, ['max_per_week' => 3]);
        $this->assertSame(3, $policy->effectiveMaxPerWeek($prefs, $now));

        // Cooling (8-30d): tier cap 2.
        $prefs = $prefService->update($user, [
            'max_per_week' => 5,
            'last_active_at' => $now->copy()->subDays(15),
        ]);
        $this->assertSame('cooling', $policy->engagementTier($prefs, $now));
        $this->assertSame(2, $policy->effectiveMaxPerWeek($prefs, $now));

        // Dormant (> 30d or null): tier cap 1.
        $prefs = $prefService->update($user, ['last_active_at' => $now->copy()->subDays(45)]);
        $this->assertSame('dormant', $policy->engagementTier($prefs, $now));
        $this->assertSame(1, $policy->effectiveMaxPerWeek($prefs, $now));

        // Backoff >= 3 halves cap (min 1); >= 6 caps to 1; >= 10 pauses digest/tips but allows matching_job.
        $prefs = $prefService->update($user, [
            'max_per_week' => 5,
            'last_active_at' => $now->copy()->subDays(2),
            'consecutive_unopened' => 3,
            'backoff_level' => 1,
        ]);
        $this->assertSame(2, $policy->effectiveMaxPerWeek($prefs, $now));

        $prefs = $prefService->update($user, ['consecutive_unopened' => 6, 'backoff_level' => 2]);
        $this->assertSame(1, $policy->effectiveMaxPerWeek($prefs, $now));

        $prefs = $prefService->update($user, ['consecutive_unopened' => 10, 'backoff_level' => 3]);
        $digestCandidate = new DailyNotificationCandidate('city_daily_digest', 'city_daily_digest', 'jobs', 'screen', 'jobs?city=riyadh');
        $tipCandidate = new DailyNotificationCandidate('daily_tip', 'daily_tip', 'tip', 'screen', 'home');
        $matchCandidate = new DailyNotificationCandidate('matching_job', 'matching_job', 'job', 'screen', 'jobs/1');

        $this->assertFalse($policy->evaluate($user, $prefs, $digestCandidate, collect(), $now)['allowed']);
        $this->assertSame('backoff_paused', $policy->evaluate($user, $prefs, $digestCandidate, collect(), $now)['reason']);
        $this->assertSame('backoff_paused', $policy->evaluate($user, $prefs, $tipCandidate, collect(), $now)['reason']);
        $this->assertTrue($policy->evaluate($user, $prefs, $matchCandidate, collect(), $now)['allowed']);

        // Opening a notification via API resets consecutive_unopened & backoff_level and increments campaign opened_count.
        $campaign = NotificationCampaign::query()->create([
            'title_ar' => 'حملة الرياض',
            'body_ar' => 'وظائف جديدة في الرياض',
            'target_city' => 'riyadh',
            'status' => NotificationCampaign::STATUS_SENT,
        ]);
        $mobileNotif = $user->mobileNotifications()->create([
            'type' => 'jobs',
            'title' => 'حملة الرياض',
            'body' => 'وظائف جديدة في الرياض',
        ]);
        $decision = NotificationDecision::query()->create([
            'user_id' => $user->id,
            'mobile_notification_id' => $mobileNotif->id,
            'source' => NotificationDecision::SOURCE_CAMPAIGN,
            'campaign_id' => $campaign->id,
            'rule_key' => 'campaign',
            'template_key' => 'campaign',
            'idempotency_key' => 'campaign:'.$campaign->id.':user:'.$user->id,
            'status' => 'accepted',
            'queued_at' => $now->copy()->subHours(2),
            'accepted_at' => $now->copy()->subHours(2),
        ]);

        Sanctum::actingAs($user);
        $this->postJson("/api/mobile/notifications/{$mobileNotif->id}/opened", [
            'decision_id' => $decision->id,
        ])->assertOk();

        $decision->refresh();
        $campaign->refresh();
        $prefs->refresh();

        $this->assertNotNull($decision->opened_at);
        $this->assertSame('opened', $decision->status);
        $this->assertSame(1, $campaign->opened_count);
        $this->assertSame(0, $prefs->consecutive_unopened);
        $this->assertSame(0, $prefs->backoff_level);
    }

    public function test_unified_one_push_per_local_day_ledger_reconciles_planner_and_campaign(): void
    {
        $now = Carbon::parse('2026-12-17 15:00:00', 'UTC'); // 18:00 Riyadh (+180)
        Carbon::setTestNow($now);

        $user = $this->verifiedUserWithToken();
        $prefService = app(NotificationPreferenceService::class);
        $prefService->update($user, [
            'preferred_city' => 'riyadh',
            'language' => 'ar',
            'timezone_offset_minutes' => 180,
            'preferred_time' => '18:00',
            'last_active_at' => $now->copy()->subDays(2),
        ]);

        $firebase = Mockery::mock(FirebaseNotificationService::class)->makePartial();
        $firebase->shouldReceive('sendToTokens')->andReturn(['total' => 1, 'successes' => 1, 'failures' => 0, 'invalid_tokens' => []]);
        $this->app->instance(FirebaseNotificationService::class, $firebase);

        // 1. Dispatch a city campaign to Riyadh -> user receives 1 push + 1 inbox mirror + 1 decision.
        $campaign = NotificationCampaign::query()->create([
            'title_ar' => 'وظائف الرياض اليوم',
            'title_en' => 'Riyadh jobs today',
            'body_ar' => 'تتوفر فرص جديدة في الرياض',
            'body_en' => 'New openings in Riyadh',
            'target_city' => 'riyadh',
            'deep_link_type' => 'jobs',
            'urgent_bypass_quiet_hours' => false,
            'status' => NotificationCampaign::STATUS_DRAFT,
        ]);

        $result = app(NotificationCampaignService::class)->processCampaign($campaign, $now);
        $this->assertSame(['sent' => 1, 'skipped' => 0], $result);

        $campaign->refresh();
        $this->assertSame(NotificationCampaign::STATUS_SENT, $campaign->status);
        $this->assertSame(1, $campaign->sent_count);
        $this->assertSame(0, $campaign->skipped_count);
        $this->assertSame(1, MobileNotification::query()->where('user_id', $user->id)->count());
        $this->assertSame(1, NotificationDecision::query()->where('user_id', $user->id)->where('source', 'campaign')->where('campaign_id', $campaign->id)->count());
        $this->assertSame(1, $prefService->forUser($user)->consecutive_unopened);

        // 2. Planner runs later the same local day -> MUST skip due to unified daily_cap (no double-ping).
        $plannerResult = app(DailyNotificationPlanner::class)->planForUser($user);
        $this->assertSame('skipped', $plannerResult);

        // 3. A second non-urgent campaign on the same day MUST also skip.
        $campaign2 = NotificationCampaign::query()->create([
            'title_ar' => 'حملة ثانية',
            'body_ar' => 'لا يجب أن تصل في نفس اليوم',
            'target_city' => 'riyadh',
            'deep_link_type' => 'jobs',
            'urgent_bypass_quiet_hours' => false,
            'status' => NotificationCampaign::STATUS_DRAFT,
        ]);
        $result2 = app(NotificationCampaignService::class)->processCampaign($campaign2, $now->copy()->addMinutes(10));
        $this->assertSame(['sent' => 0, 'skipped' => 1], $result2);

        // 4. An urgent campaign with urgent_bypass_quiet_hours = true DOES bypass daily cap & quiet hours.
        $urgentCampaign = NotificationCampaign::query()->create([
            'title_ar' => 'تنبيه عاجل',
            'body_ar' => 'تحديث مهم',
            'target_city' => 'riyadh',
            'deep_link_type' => 'home',
            'urgent_bypass_quiet_hours' => true,
            'status' => NotificationCampaign::STATUS_DRAFT,
        ]);
        $urgentResult = app(NotificationCampaignService::class)->processCampaign($urgentCampaign, $now->copy()->addHours(5));
        $this->assertSame(['sent' => 1, 'skipped' => 0], $urgentResult);
    }

    public function test_campaign_targets_city_and_language_and_mirrors_bilingual_copy(): void
    {
        $now = Carbon::parse('2026-12-17 15:00:00', 'UTC');
        Carbon::setTestNow($now);

        $riyadhEn = $this->verifiedUserWithToken();
        $jeddahEn = $this->verifiedUserWithToken();
        $riyadhAr = $this->verifiedUserWithToken();

        $prefService = app(NotificationPreferenceService::class);
        $prefService->update($riyadhEn, ['preferred_city' => 'riyadh', 'language' => 'en', 'last_active_at' => $now->copy()->subDays(2)]);
        $prefService->update($jeddahEn, ['preferred_city' => 'jeddah', 'language' => 'en', 'last_active_at' => $now->copy()->subDays(2)]);
        $prefService->update($riyadhAr, ['preferred_city' => 'riyadh', 'language' => 'ar', 'last_active_at' => $now->copy()->subDays(2)]);

        $sentPayloads = [];
        $firebase = Mockery::mock(FirebaseNotificationService::class)->makePartial();
        $firebase->shouldReceive('sendToTokens')->andReturnUsing(function ($tokens, $title, $body, $data) use (&$sentPayloads) {
            $sentPayloads[] = compact('title', 'body', 'data');

            return ['total' => 1, 'successes' => 1, 'failures' => 0, 'invalid_tokens' => []];
        });
        $this->app->instance(FirebaseNotificationService::class, $firebase);

        $campaign = NotificationCampaign::query()->create([
            'title_ar' => 'فرص الرياض',
            'title_en' => 'Riyadh Opportunities',
            'body_ar' => 'تصفح الوظائف الآن',
            'body_en' => 'Browse jobs now',
            'target_city' => 'riyadh',
            'target_language' => 'en',
            'deep_link_type' => 'jobs',
            'status' => NotificationCampaign::STATUS_DRAFT,
        ]);

        $service = app(NotificationCampaignService::class);
        $this->assertSame(1, $service->estimateAudienceCount('riyadh', 'en'));

        $result = $service->processCampaign($campaign, $now);
        $this->assertSame(['sent' => 1, 'skipped' => 0], $result);
        $this->assertCount(1, $sentPayloads);
        $this->assertSame('Riyadh Opportunities', $sentPayloads[0]['title']);
        $this->assertSame('jobs', $sentPayloads[0]['data']['type']);
        $this->assertSame('riyadh', $sentPayloads[0]['data']['city']);
        $this->assertArrayHasKey('decision_id', $sentPayloads[0]['data']);
        $this->assertArrayHasKey('notification_id', $sentPayloads[0]['data']);

        $this->assertSame(1, MobileNotification::query()->where('user_id', $riyadhEn->id)->count());
        $this->assertSame(0, MobileNotification::query()->where('user_id', $jeddahEn->id)->count());
        $this->assertSame(0, MobileNotification::query()->where('user_id', $riyadhAr->id)->count());
    }

    public function test_preferences_api_validates_and_persists_city_and_granular_toggles(): void
    {
        $user = $this->verifiedUserWithToken();
        Sanctum::actingAs($user);

        $this->getJson('/api/mobile/notification-preferences')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'enabled',
                    'preferred_city',
                    'city_digest_enabled',
                    'general_tips_enabled',
                    'consecutive_unopened',
                    'backoff_level',
                ],
            ]);

        // Arabic city name normalizes to canonical slug.
        $this->putJson('/api/mobile/notification-preferences', [
            'preferred_city' => 'الرياض',
            'city_digest_enabled' => true,
            'general_tips_enabled' => false,
        ])
            ->assertOk()
            ->assertJsonPath('data.preferred_city', 'riyadh')
            ->assertJsonPath('data.city_digest_enabled', true)
            ->assertJsonPath('data.general_tips_enabled', false);

        // Policy respects general_tips_enabled = false.
        $now = Carbon::parse('2026-12-17 15:00:00', 'UTC');
        $prefs = app(NotificationPreferenceService::class)->update($user, ['last_active_at' => $now->copy()->subDays(2)]);
        $tip = new DailyNotificationCandidate('daily_tip', 'daily_tip', 'tip', 'screen', 'home');
        $eval = app(NotificationPolicyService::class)->evaluate($user, $prefs, $tip, collect(), $now);
        $this->assertFalse($eval['allowed']);
        $this->assertSame('general_tips_disabled', $eval['reason']);

        // Invalid city rejected with 422.
        $this->putJson('/api/mobile/notification-preferences', [
            'preferred_city' => 'not-a-real-city-xyz-999',
        ])->assertUnprocessable()->assertJsonValidationErrors(['preferred_city']);
    }

    public function test_planned_city_digest_job_sends_city_and_channel_id_and_increments_unopened(): void
    {
        $user = $this->verifiedUserWithToken();
        $prefService = app(NotificationPreferenceService::class);
        $prefService->update($user, ['preferred_city' => 'riyadh', 'language' => 'en']);

        $captured = null;
        $firebase = Mockery::mock(FirebaseNotificationService::class)->makePartial();
        $firebase->shouldReceive('sendToTokens')->andReturnUsing(function ($tokens, $title, $body, $data) use (&$captured) {
            $captured = compact('title', 'body', 'data');

            return ['total' => 1, 'successes' => 1, 'failures' => 0, 'invalid_tokens' => []];
        });
        $this->app->instance(FirebaseNotificationService::class, $firebase);

        $decision = NotificationDecision::query()->create([
            'user_id' => $user->id,
            'source' => NotificationDecision::SOURCE_PLANNER,
            'rule_key' => 'city_daily_digest',
            'template_key' => 'city_daily_digest',
            'context' => [
                'type' => 'jobs',
                'action_type' => 'screen',
                'action_url' => 'jobs?city=riyadh',
                'language' => 'en',
                'scope' => 'city',
                'city' => 'riyadh',
                'city_name_ar' => 'الرياض',
                'city_name_en' => 'Riyadh',
                'count' => 7,
                'channel_id' => 'sirati_city_digest',
            ],
            'idempotency_key' => 'daily:'.$user->id.':city_daily_digest:2026-12-17',
            'scheduled_for' => now(),
            'status' => 'queued',
            'queued_at' => now(),
        ]);

        (new SendPlannedNotificationJob($decision->id))->handle(
            $firebase,
            app(NotificationTemplateService::class),
        );

        $this->assertNotNull($captured);
        $this->assertSame('jobs', $captured['data']['type']);
        $this->assertSame('riyadh', $captured['data']['city']);
        $this->assertSame('sirati_city_digest', $captured['data']['channel_id']);
        $this->assertSame((string) $decision->id, $captured['data']['decision_id']);
        $this->assertSame(1, $prefService->forUser($user)->consecutive_unopened);
    }

    public function test_admin_campaign_endpoints_fail_closed_for_non_admins(): void
    {
        $nonAdmin = $this->verifiedUserWithToken(['email' => 'regular@example.com']);

        $response = $this->actingAs($nonAdmin)
            ->post('/admin/notifications/send', [
                'title' => 'Unauthorized broadcast',
                'body' => 'Should be blocked',
                'audience' => 'all',
                'target_city' => 'riyadh',
            ]);

        $this->assertContains($response->getStatusCode(), [302, 401, 403]);
        $this->assertSame(0, NotificationCampaign::query()->count());
    }

    public function test_c8_planner_falls_through_per_rule_denials_and_short_circuits_user_wide_denials(): void
    {
        Bus::fake([SendPlannedNotificationJob::class]);
        $now = Carbon::parse('2026-12-17 15:00:00', 'UTC'); // 18:00 Riyadh (+180)
        Carbon::setTestNow($now);

        $title = JobTitle::query()->create([
            'slug' => 'backend-engineer',
            'name_ar' => 'مهندس خلفية',
            'name_en' => 'Backend Engineer',
            'category' => 'software',
            'keywords' => ['php', 'laravel', 'backend', 'api'],
            'is_active' => true,
        ]);

        for ($i = 1; $i <= 6; $i++) {
            $this->makeJob([
                'title' => "Senior PHP Laravel Backend Engineer {$i}",
                'body' => 'Backend API PHP Laravel software development.',
                'city' => 'riyadh',
                'city_slugs' => ['riyadh'],
                'job_title_id' => $title->id,
                'category' => 'software',
                'published_at' => $now->copy()->subHours(2),
            ]);
        }

        $prefService = app(NotificationPreferenceService::class);
        $candService = app(DailyNotificationCandidateService::class);
        $planner = app(DailyNotificationPlanner::class);
        $candService->flushLookupCaches();

        // (a) general_tips_enabled=false + low ATS score -> skips low_ats_score, plans city_daily_digest.
        $u1 = $this->verifiedUserWithToken();
        $prefService->update($u1, [
            'preferred_city' => 'riyadh',
            'city_digest_enabled' => true,
            'general_tips_enabled' => false,
            'last_active_at' => $now->copy()->subDays(2),
        ]);
        CvAnalysis::query()->create([
            'user_id' => $u1->id,
            'target_job_title' => 'Office Clerk',
            'score_total' => 45,
            'grade' => 'D',
            'job_match' => 40,
            'input_method' => 'paste',
            'resume_text' => 'Short CV',
            'criteria' => [],
            'strengths' => [],
            'weaknesses' => [],
            'keywords_found' => [],
            'keywords_missing' => [],
            'quick_wins' => [],
        ]);

        $this->assertSame('low_ats_score', $candService->forUser($u1)?->ruleKey);
        $this->assertSame('planned', $planner->planForUser($u1));
        $d1 = NotificationDecision::query()->where('user_id', $u1->id)->firstOrFail();
        $this->assertSame('city_daily_digest', $d1->rule_key);

        // (b) consecutive_unopened=10 (backoff_paused) + low ATS score + matching job -> plans matching_job.
        $u2 = $this->verifiedUserWithToken(['job_title_id' => $title->id]);
        $prefService->update($u2, [
            'preferred_city' => 'riyadh',
            'city_digest_enabled' => true,
            'general_tips_enabled' => true,
            'consecutive_unopened' => 10,
            'backoff_level' => 3,
            'last_active_at' => $now->copy()->subDays(2),
        ]);
        CvAnalysis::query()->create([
            'user_id' => $u2->id,
            'target_job_title' => 'Backend Engineer',
            'score_total' => 42,
            'grade' => 'D',
            'job_match' => 35,
            'input_method' => 'paste',
            'resume_text' => 'PHP Laravel backend API developer',
            'criteria' => [],
            'strengths' => [],
            'weaknesses' => [],
            'keywords_found' => [],
            'keywords_missing' => [],
            'quick_wins' => [],
        ]);

        $this->assertSame('planned', $planner->planForUser($u2));
        $d2 = NotificationDecision::query()->where('user_id', $u2->id)->firstOrFail();
        $this->assertSame('matching_job', $d2->rule_key);

        // (c) User-wide denial (opted_out) still short-circuits to skipped.
        $u3 = $this->verifiedUserWithToken(['job_title_id' => $title->id]);
        $prefService->update($u3, [
            'enabled' => false,
            'preferred_city' => 'riyadh',
            'last_active_at' => $now->copy()->subDays(2),
        ]);
        $this->assertSame('skipped', $planner->planForUser($u3));
        $this->assertSame(0, NotificationDecision::query()->where('user_id', $u3->id)->count());
    }

    public function test_c9_render_threads_language_for_english_city_digest_templates(): void
    {
        $templates = app(NotificationTemplateService::class);

        $cases = [
            new DailyNotificationCandidate('city_daily_digest', 'city_daily_digest', 'jobs', 'screen', 'jobs?city=riyadh', [
                'scope' => 'city',
                'city' => 'riyadh',
                'city_name_ar' => 'الرياض',
                'city_name_en' => 'Riyadh',
                'count' => 6,
                'role_ar' => 'مهندس برمجيات',
                'role_en' => 'Software Engineer',
            ]),
            new DailyNotificationCandidate('city_daily_digest', 'city_daily_digest', 'jobs', 'screen', 'jobs?city=dammam', [
                'scope' => 'metro',
                'city' => 'dammam',
                'city_name_ar' => 'الخبر',
                'city_name_en' => 'Khobar',
                'region_label_ar' => 'الدمام',
                'region_label_en' => 'Dammam',
                'count' => 5,
            ]),
            new DailyNotificationCandidate('city_daily_digest', 'city_daily_digest', 'jobs', 'screen', 'jobs', [
                'scope' => 'national',
                'city_name_ar' => 'الرياض',
                'city_name_en' => 'Riyadh',
                'count' => 3,
            ]),
        ];

        foreach ($cases as $candidate) {
            // Note: $candidate->context intentionally omits 'language'.
            $en = $templates->render($candidate, 'en');
            $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', $en['title'], $en['title']);
            $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', $en['body'], $en['body']);
        }

        $nationalEn = $templates->render($cases[2], 'en');
        $this->assertStringContainsString('your field', $nationalEn['body']);

        $nationalAr = $templates->render($cases[2], 'ar');
        $this->assertStringContainsString('تخصصك', $nationalAr['body']);
    }

    public function test_c10_smart_and_field_job_arb_keys_and_parameterized_title_recognise(): void
    {
        $templates = app(NotificationTemplateService::class);
        $serverText = app(ServerText::class);

        // Smart job alert & field job alert render cleanly in both languages.
        foreach (['ar', 'en'] as $lang) {
            $smart = $templates->smartJobAlert('Cloud Architect', 'STC', 88);
            $this->assertStringNotContainsString('{', $smart->title($lang));
            $this->assertStringNotContainsString('{', $smart->body($lang));
            $this->assertStringContainsString('88', $smart->body($lang));

            $field = $templates->fieldJobAlert('Cloud Architect', 'software', 'STC', 'Riyadh', $lang);
            $this->assertStringNotContainsString('{', $field['title']);
            $this->assertStringNotContainsString('{', $field['body']);
            $this->assertStringContainsString('Cloud Architect', $field['body']);

            // Recognise parameterized city digest title + body.
            $digestCand = new DailyNotificationCandidate('city_daily_digest', 'city_daily_digest', 'jobs', 'screen', 'jobs?city=riyadh', [
                'scope' => 'city',
                'city_name_ar' => 'الرياض',
                'city_name_en' => 'Riyadh',
                'count' => 7,
                'role_ar' => 'مهندس سحابة',
                'role_en' => 'Cloud Architect',
            ]);
            $rendered = $templates->render($digestCand, $lang);
            $recognised = $templates->recognise($rendered['title'], $rendered['body'], $serverText);
            $this->assertNotNull($recognised, "Failed to recognise city digest in {$lang}");
            $this->assertSame('serverNotifyCityDigestTitle', $recognised->titleKey);
            $this->assertSame('serverNotifyCityDigestBodyCityRole', $recognised->bodyKey);
            $this->assertSame('7', $recognised->params['count']);

            // Recognise parameterized field job alert title + body.
            $recognisedField = $templates->recognise($field['title'], $field['body'], $serverText);
            $this->assertNotNull($recognisedField, "Failed to recognise field job alert in {$lang}");
            $this->assertSame('serverNotifyFieldJobTitle', $recognisedField->titleKey);
            $this->assertSame('serverNotifyFieldJobBodyCompanyCity', $recognisedField->bodyKey);
            $this->assertSame('Cloud Architect', $recognisedField->params['jobTitle']);
            $this->assertSame('STC', $recognisedField->params['company']);
            $this->assertSame('Riyadh', $recognisedField->params['city']);
        }
    }

    public function test_c11_smart_job_alert_channel_isolation_and_exact_24h_cooldown_boundary(): void
    {
        $policy = app(NotificationPolicyService::class);
        $now = Carbon::parse('2026-12-17 15:00:00', 'UTC'); // 18:00 Riyadh (+180)
        $user = $this->verifiedUserWithToken();
        $prefs = app(NotificationPreferenceService::class)->update($user, [
            'max_per_week' => 5,
            'last_active_at' => $now->copy()->subDays(1),
        ]);

        // (a) Planner push 2h ago must NOT block evaluateSmartJobAlert().
        $plannerDecision = new NotificationDecision([
            'user_id' => $user->id,
            'source' => NotificationDecision::SOURCE_PLANNER,
            'rule_key' => 'city_daily_digest',
            'status' => 'accepted',
            'queued_at' => $now->copy()->subHours(2),
        ]);
        $evalSmartAfterPlanner = $policy->evaluateSmartJobAlert($user, $prefs, collect([$plannerDecision]), $now, true);
        $this->assertTrue($evalSmartAfterPlanner['allowed'], 'Smart job alert should be isolated from planner push.');

        // A prior SOURCE_SMART_JOB_ALERT 2h ago MUST still be capped.
        $smartDecision = new NotificationDecision([
            'user_id' => $user->id,
            'source' => NotificationDecision::SOURCE_SMART_JOB_ALERT,
            'rule_key' => 'matching_job',
            'status' => 'accepted',
            'queued_at' => $now->copy()->subHours(2),
        ]);
        $evalSmartAfterSmart = $policy->evaluateSmartJobAlert($user, $prefs, collect([$smartDecision]), $now, true);
        $this->assertFalse($evalSmartAfterSmart['allowed']);
        $this->assertSame('daily_cap', $evalSmartAfterSmart['reason']);

        // (b) Smart job alert 2h ago must NOT block planner evaluate() via min_gap.
        $digestCand = new DailyNotificationCandidate('city_daily_digest', 'city_daily_digest', 'jobs', 'screen', 'jobs?city=riyadh');
        $evalPlannerAfterSmart = $policy->evaluate($user, $prefs, $digestCand, collect([$smartDecision]), $now);
        $this->assertTrue($evalPlannerAfterSmart['allowed'], 'Planner digest should not hit min_gap from smart_job_alert.');

        // (c) Day-2 city_daily_digest at exact 24h boundary passes rule_cooldown; 23h59m is still denied.
        $exact24h = new NotificationDecision([
            'user_id' => $user->id,
            'source' => NotificationDecision::SOURCE_PLANNER,
            'rule_key' => 'city_daily_digest',
            'status' => 'accepted',
            'queued_at' => $now->copy()->subHours(24),
        ]);
        $this->assertTrue($policy->evaluate($user, $prefs, $digestCand, collect([$exact24h]), $now)['allowed']);

        $under24h = new NotificationDecision([
            'user_id' => $user->id,
            'source' => NotificationDecision::SOURCE_PLANNER,
            'rule_key' => 'city_daily_digest',
            'status' => 'accepted',
            'queued_at' => $now->copy()->subHours(23)->subMinutes(59),
        ]);
        $evalUnder = $policy->evaluate($user, $prefs, $digestCand, collect([$under24h]), $now);
        $this->assertFalse($evalUnder['allowed']);
    }

    public function test_c12_city_daily_digest_edge_cases(): void
    {
        $now = Carbon::parse('2026-12-17 15:00:00', 'UTC');
        Carbon::setTestNow($now);
        $candidates = app(DailyNotificationCandidateService::class);
        $prefService = app(NotificationPreferenceService::class);

        // (a) isOther() catch-all job title must NOT bypass 5-job gate or leak 'أخرى'/'Other'.
        $otherTitle = JobTitle::query()->create([
            'slug' => 'other',
            'name_ar' => 'أخرى',
            'name_en' => 'Other',
            'category' => 'general',
            'is_active' => true,
        ]);
        $this->makeJob(['city' => 'jeddah', 'city_slugs' => ['jeddah'], 'job_title_id' => $otherTitle->id]);
        $uOther = $this->verifiedUserWithToken(['job_title_id' => $otherTitle->id]);
        $prefService->update($uOther, ['preferred_city' => 'jeddah', 'city_digest_enabled' => true]);
        $candidates->flushLookupCaches();
        $this->assertNull($candidates->cityDailyDigest($uOther->refresh()));

        // (b) Step 4 matches legacy city='remote' (is_remote=false, city_slugs=null) and mixed-case city_slugs.
        JobNews::query()->delete();
        for ($i = 0; $i < 4; $i++) {
            $this->makeJob(['city' => 'remote', 'city_slugs' => null, 'is_remote' => false]);
        }
        $this->makeJob(['city' => null, 'city_slugs' => ['REMOTE'], 'is_remote' => false]);
        $uRemote = $this->verifiedUserWithToken();
        $prefService->update($uRemote, ['preferred_city' => 'remote', 'city_digest_enabled' => true]);
        $candidates->flushLookupCaches();
        $remoteDigest = $candidates->cityDailyDigest($uRemote->refresh());
        $this->assertNotNull($remoteDigest);
        $this->assertSame(5, $remoteDigest->context['count']);

        // (c) Raw Arabic preferred_city normalizes via resolveRaw(); 'other' is ignored.
        JobNews::query()->delete();
        for ($i = 0; $i < 5; $i++) {
            $this->makeJob(['city' => 'riyadh', 'city_slugs' => ['riyadh']]);
        }
        $uArCity = $this->verifiedUserWithToken();
        $prefService->update($uArCity, ['preferred_city' => 'الرياض', 'city_digest_enabled' => true]);
        $candidates->flushLookupCaches();
        $arCityDigest = $candidates->cityDailyDigest($uArCity->refresh());
        $this->assertNotNull($arCityDigest);
        $this->assertSame('riyadh', $arCityDigest->context['preferred_city']);
        $this->assertSame('jobs?city=riyadh', $arCityDigest->actionUrl);

        $uOtherCity = $this->verifiedUserWithToken(['city_code' => null, 'location' => null]);
        $prefService->update($uOtherCity, ['preferred_city' => 'other', 'city_digest_enabled' => true]);
        $this->assertNull($candidates->cityDailyDigest($uOtherCity->refresh()));

        // (d) Metro fallback picks sibling with MOST matching jobs (jubail=6 vs dammam=0) and links to it.
        JobNews::query()->delete();
        for ($i = 0; $i < 6; $i++) {
            $this->makeJob(['city' => 'jubail', 'city_slugs' => ['jubail']]);
        }
        $uKhobar = $this->verifiedUserWithToken();
        $prefService->update($uKhobar, ['preferred_city' => 'khobar', 'city_digest_enabled' => true]);
        $candidates->flushLookupCaches();
        $metroDigest = $candidates->cityDailyDigest($uKhobar->refresh());
        $this->assertNotNull($metroDigest);
        $this->assertSame('metro', $metroDigest->context['scope']);
        $this->assertSame('jubail', $metroDigest->context['city']);
        $this->assertSame('jobs?city=jubail', $metroDigest->actionUrl);
        $this->assertSame('Jubail', $metroDigest->context['region_label_en']);

        // (e) minJobs config <= 0 is clamped to >= 1 so 0 jobs never emits a digest.
        config(['smart_notifications.city_digest_min_jobs' => 0]);
        JobNews::query()->delete();
        $this->makeJob(['city' => 'tabuk', 'city_slugs' => ['tabuk']]); // 1 unrelated city job so recentJobs is non-empty
        $candidates->flushLookupCaches();
        $this->assertNull($candidates->cityDailyDigest($uKhobar->refresh()));
    }

    public function test_c13_c14_c15_migration_rollback_campaign_defaults_channel_id_and_new_user_tier(): void
    {
        // C13 + C14(a): NotificationCampaign defaults to 'draft' and does NOT freeze title_en into title_ar.
        $campaign = NotificationCampaign::query()->create([
            'title_en' => 'Original English Title',
            'body_en' => 'Original English Body',
        ]);
        $campaign->refresh();
        $this->assertSame(NotificationCampaign::STATUS_DRAFT, $campaign->status);
        $this->assertNull($campaign->title_ar);
        $this->assertNull($campaign->body_ar);

        $campaign->update(['title_en' => 'Updated English Title', 'body_en' => 'Updated English Body']);
        $campaign->refresh();
        $this->assertSame('Updated English Title', $campaign->copyForLanguage('ar')['title']);
        $this->assertSame('Updated English Body', $campaign->copyForLanguage('ar')['body']);

        // C14(b): SmartJobAlertService includes channel_id='sirati_job_alerts'.
        Bus::fake([SendPushNotificationJob::class]);
        $title = JobTitle::query()->create([
            'slug' => 'devops-engineer',
            'name_ar' => 'مهندس ديف أوبس',
            'name_en' => 'DevOps Engineer',
            'category' => 'software',
            'keywords' => ['devops', 'kubernetes', 'docker', 'terraform'],
            'is_active' => true,
        ]);
        $alertUser = $this->verifiedUserWithToken(['job_title_id' => $title->id]);
        $now = Carbon::parse('2026-12-17 12:00:00', 'UTC');
        app(NotificationPreferenceService::class)->update($alertUser, [
            'language' => 'en',
            'last_active_at' => $now->copy()->subDays(1),
        ]);
        $job = $this->makeJob([
            'title' => 'Senior DevOps Kubernetes Engineer',
            'body' => 'DevOps Kubernetes Docker Terraform infrastructure.',
            'job_title_id' => $title->id,
            'category' => 'software',
            'city' => 'riyadh',
            'published_at' => $now,
        ]);
        $res = app(SmartJobAlertService::class)->notifyForJob($job, $now);
        $this->assertSame(1, $res['sent']);
        $dispatched = Bus::dispatched(SendPushNotificationJob::class)->first();
        $this->assertNotNull($dispatched);
        $this->assertSame('sirati_job_alerts', $dispatched->data['channel_id'] ?? null);

        // C15: New user's NotificationPreference has non-null last_active_at -> 'active' tier, not 'dormant'.
        $freshUser = $this->verifiedUserWithToken();
        $freshPref = app(NotificationPreferenceService::class)->forUser($freshUser);
        $this->assertNotNull($freshPref->last_active_at);
        $policy = app(NotificationPolicyService::class);
        $this->assertSame('active', $policy->engagementTier($freshPref, now()));
        $this->assertGreaterThan(1, $policy->effectiveMaxPerWeek($freshPref, now()));

        // C13: Migration down() + up() succeeds cleanly on SQLite without indexed-column drop failure.
        $migration = require database_path('migrations/2026_12_17_100001_enhance_notifications_for_city_targeting_and_campaigns.php');
        $migration->down();
        $migration->up();
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('notification_preferences', 'preferred_city'));
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('notification_campaigns', 'target_city'));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function verifiedUserWithToken(array $attributes = []): User
    {
        $user = User::factory()->create(array_merge([
            'email_verified_at' => now(),
        ], $attributes));

        UserFcmToken::query()->create([
            'user_id' => $user->id,
            'token' => 'fcm-'.Str::random(24),
            'platform' => 'android',
            'is_active' => true,
        ]);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeJob(array $overrides = []): JobNews
    {
        return JobNews::query()->create(array_merge([
            'language' => 'ar',
            'title' => 'Sample Job '.Str::random(5),
            'company' => 'Acme KSA',
            'city' => 'riyadh',
            'is_remote' => false,
            'body' => 'Job description',
            'category' => 'general',
            'is_published' => true,
            'published_at' => now()->subHours(2),
        ], $overrides));
    }
}
