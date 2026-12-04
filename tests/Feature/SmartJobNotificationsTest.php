<?php

namespace Tests\Feature;

use App\Jobs\SendPlannedNotificationJob;
use App\Jobs\SendPushNotificationJob;
use App\Models\CvAnalysis;
use App\Models\GeneratedCv;
use App\Models\JobNews;
use App\Models\JobTitle;
use App\Models\MobileNotification;
use App\Models\NotificationDecision;
use App\Models\User;
use App\Models\UserFcmToken;
use App\Services\FirebaseNotificationService;
use App\Services\Notifications\DailyNotificationCandidateService;
use App\Services\Notifications\DailyNotificationPlanner;
use App\Services\Notifications\NotificationPreferenceService;
use App\Services\Notifications\NotificationTemplateService;
use App\Services\Notifications\SmartJobAlertService;
use App\Services\Notifications\SmartJobMatchScorer;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class SmartJobNotificationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'smart_notifications.enabled' => true,
            'smart_notifications.smart_job_alert_min_percent' => 75,
            'smart_notifications.smart_job_alert_max_per_day' => 1,
            'smart_notifications.minimum_gap_hours' => 24,
            'smart_notifications.default_max_per_week' => 4,
            'smart_notifications.job_match_min_score' => 2,
            'smart_notifications.delivery_window_minutes' => 120,
            'smart_notifications.recent_activity_hours' => 3,
        ]);
    }

    public function test_match_scorer_invariants_bounds_zero_match_and_location_monotonicity(): void
    {
        mt_srand(42);

        $roles = [
            JobTitle::query()->create([
                'slug' => 'cloud-architect',
                'name_ar' => 'مهندس سحابة',
                'name_en' => 'Cloud Architect',
                'category' => 'software',
                'keywords' => ['aws', 'kubernetes', 'terraform', 'cloud', 'devops', 'سحابة'],
                'is_active' => true,
                'sort_order' => 1,
            ]),
            JobTitle::query()->create([
                'slug' => 'clinical-pharmacist',
                'name_ar' => 'صيدلي سريري',
                'name_en' => 'Clinical Pharmacist',
                'category' => 'healthcare',
                'keywords' => ['pharmacy', 'clinical', 'medication', 'صيدلي', 'دواء', 'سريري'],
                'is_active' => true,
                'sort_order' => 2,
            ]),
            JobTitle::query()->create([
                'slug' => 'project-manager',
                'name_ar' => 'إدارة المشاريع',
                'name_en' => 'Project Manager',
                'category' => 'management',
                'keywords' => ['pmp', 'agile', 'scrum', 'إدارة المشاريع', 'تخطيط'],
                'is_active' => true,
                'sort_order' => 3,
            ]),
        ];

        $scorer = app(SmartJobMatchScorer::class);

        foreach ($roles as $idx => $role) {
            $user = $this->verifiedUserWithToken([
                'job_title_id' => $role->id,
                'location' => 'الرياض',
            ]);

            // Unrelated job in the SAME city and marked remote must still score 0%.
            $unrelated = JobNews::query()->create([
                'language' => 'en',
                'title' => 'Executive Pastry Chef '.Str::random(5),
                'body' => 'Artisan sourdough baking and patisserie menu planning.',
                'city' => 'riyadh',
                'location' => 'Riyadh',
                'is_remote' => true,
                'is_published' => true,
                'published_at' => now(),
            ]);

            $unrelatedScore = $scorer->score($user, $unrelated);
            $this->assertSame(0, $unrelatedScore['match_percent']);
            $this->assertSame(0, $unrelatedScore['location_bonus']);

            // Matched job in a different city (non-remote) vs remote vs same city.
            $kw = $role->keywords;
            $baseTitle = $kw[0].' '.$kw[1].' Specialist '.Str::random(4);
            $baseBody = 'Looking for '.$kw[2].' expertise.';

            $otherCityJob = JobNews::query()->create([
                'language' => 'en',
                'title' => $baseTitle,
                'body' => $baseBody,
                'city' => 'jeddah',
                'location' => 'Jeddah',
                'is_remote' => false,
                'is_published' => true,
                'published_at' => now(),
            ]);

            $remoteJob = JobNews::query()->create([
                'language' => 'en',
                'title' => $baseTitle,
                'body' => $baseBody,
                'city' => 'jeddah',
                'location' => 'Remote',
                'is_remote' => true,
                'is_published' => true,
                'published_at' => now(),
            ]);

            $sameCityJob = JobNews::query()->create([
                'language' => 'en',
                'title' => $baseTitle,
                'body' => $baseBody,
                'city' => 'riyadh',
                'location' => 'Riyadh',
                'is_remote' => false,
                'is_published' => true,
                'published_at' => now(),
            ]);

            $sOther = $scorer->score($user, $otherCityJob);
            $sRemote = $scorer->score($user, $remoteJob);
            $sSame = $scorer->score($user, $sameCityJob);

            foreach ([$sOther, $sRemote, $sSame] as $s) {
                $this->assertGreaterThanOrEqual(0, $s['match_percent']);
                $this->assertLessThanOrEqual(100, $s['match_percent']);
            }

            $this->assertGreaterThan(0, $sOther['match_percent']);
            $this->assertGreaterThanOrEqual($sOther['match_percent'], $sRemote['match_percent']);
            $this->assertGreaterThanOrEqual($sRemote['match_percent'], $sSame['match_percent']);
            $this->assertSame(10, $sRemote['location_bonus']);
            $this->assertSame(15, $sSame['location_bonus']);
        }

        // Arabic normalization invariant: hamza & ta-marbuta forms match identically.
        $pmUser = $this->verifiedUserWithToken(['job_title_id' => $roles[2]->id]);
        $accented = JobNews::query()->create([
            'language' => 'ar',
            'title' => 'أخصائي إِدَارَة المشاريع',
            'body' => 'خبرة في تخطيط وتنفيذ المشاريع',
            'is_published' => true,
            'published_at' => now(),
        ]);
        $plain = JobNews::query()->create([
            'language' => 'ar',
            'title' => 'اخصائي اداره المشاريع',
            'body' => 'خبرة في تخطيط وتنفيذ المشاريع',
            'is_published' => true,
            'published_at' => now(),
        ]);

        $this->assertSame(
            $scorer->score($pmUser, $accented)['match_percent'],
            $scorer->score($pmUser, $plain)['match_percent'],
        );
    }

    public function test_smart_job_alert_respects_threshold_boundary(): void
    {
        Queue::fake();

        $role = JobTitle::query()->create([
            'slug' => 'data-analyst',
            'name_ar' => 'محلل بيانات',
            'name_en' => 'Data Analyst',
            'category' => 'data',
            'keywords' => ['sql', 'python', 'powerbi', 'tableau', 'analytics', 'excel'],
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $user = $this->verifiedUserWithToken(['job_title_id' => $role->id]);
        $this->configureOpenPreference($user);

        // Partial match without taxonomy link or city bonus.
        $job = JobNews::query()->create([
            'language' => 'en',
            'title' => 'Junior SQL Reporting Coordinator',
            'body' => 'Work with Excel sheets and monthly summaries.',
            'is_published' => true,
            'published_at' => now(),
        ]);

        $scorer = app(SmartJobMatchScorer::class);
        $actualPercent = $scorer->score($user, $job)['match_percent'];
        $this->assertGreaterThan(0, $actualPercent);
        $this->assertLessThan(100, $actualPercent);

        // Threshold strictly above actual score -> 0 alerts.
        config(['smart_notifications.smart_job_alert_min_percent' => $actualPercent + 1]);
        $alerts = app(SmartJobAlertService::class);
        $resultBelow = $alerts->notifyForJob($job, Carbon::parse('2026-07-17 13:00:00', 'UTC'));
        $this->assertSame(0, $resultBelow['sent']);
        Queue::assertNothingPushed();

        // Threshold equal to actual score -> 1 alert dispatched.
        config(['smart_notifications.smart_job_alert_min_percent' => $actualPercent]);
        $alerts->resetBatch();
        $resultAt = $alerts->notifyForJob($job, Carbon::parse('2026-07-17 13:00:00', 'UTC'));
        $this->assertSame(1, $resultAt['sent']);
        Queue::assertPushed(SendPushNotificationJob::class, 1);
    }

    public function test_deduplication_never_notifies_user_twice_for_same_job_across_channels(): void
    {
        Queue::fake();

        $role = JobTitle::query()->create([
            'slug' => 'laravel-engineer',
            'name_ar' => 'مهندس لارافيل',
            'name_en' => 'Laravel Engineer',
            'category' => 'software',
            'keywords' => ['laravel', 'php', 'mysql', 'redis', 'api'],
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $user = $this->verifiedUserWithToken([
            'job_title_id' => $role->id,
            'location' => 'Riyadh',
        ]);
        $this->configureOpenPreference($user);

        $job1 = JobNews::query()->create([
            'language' => 'en',
            'title' => 'Senior Laravel PHP Engineer',
            'company' => 'Saudi Cloud Co',
            'body' => 'Build scalable Laravel APIs with MySQL and Redis.',
            'job_title_id' => $role->id,
            'city' => 'riyadh',
            'is_published' => true,
            'published_at' => now(),
        ]);

        $job2 = JobNews::query()->create([
            'language' => 'en',
            'title' => 'Backend Laravel API Developer',
            'company' => 'FinTech KSA',
            'body' => 'PHP Laravel backend services with MySQL.',
            'job_title_id' => $role->id,
            'city' => 'riyadh',
            'is_published' => true,
            'published_at' => now()->subMinute(),
        ]);

        // 1. First alert for job1 succeeds.
        $alerts = app(SmartJobAlertService::class);
        $now = Carbon::parse('2026-07-17 13:00:00', 'UTC');
        $this->assertSame(1, $alerts->notifyForJob($job1, $now)['sent']);
        Queue::assertPushed(SendPushNotificationJob::class, 1);

        // 2. Even 48h later (past min gap & daily cap) with a fresh service instance, job1 is never resent.
        app()->forgetInstance(SmartJobAlertService::class);
        $later = $now->copy()->addHours(48);
        $this->assertSame(0, app(SmartJobAlertService::class)->notifyForJob($job1, $later)['sent']);
        Queue::assertPushed(SendPushNotificationJob::class, 1);

        // 3. Daily planner skips job1 (already notified via NotificationDecision) and picks job2!
        $candidateService = app(DailyNotificationCandidateService::class);
        $candidateService->flushLookupCaches();
        $candidate = $candidateService->forUser($user);
        $this->assertNotNull($candidate);
        $this->assertSame('matching_job', $candidate->ruleKey);
        $this->assertSame($job2->id, $candidate->context['job_id']);
        $this->assertSame("job-news/{$job2->id}?action=match", $candidate->actionUrl);
        $this->assertGreaterThanOrEqual(75, $candidate->context['match_percent']);

        // 4. If job2 already has a MobileNotification row (even without a NotificationDecision),
        //    both SmartJobAlertService and DailyNotificationCandidateService skip job2.
        $user->mobileNotifications()->create([
            'type' => 'job_match',
            'title' => 'Already sent',
            'body' => 'Already sent',
            'action_type' => 'screen',
            'action_url' => "job-news/{$job2->id}?action=match",
        ]);

        app()->forgetInstance(SmartJobAlertService::class);
        $this->assertSame(0, app(SmartJobAlertService::class)->notifyForJob($job2, $later)['sent']);

        $candidateService->flushLookupCaches();
        $nextCandidate = $candidateService->forUser($user);
        $this->assertNotSame('matching_job', $nextCandidate?->ruleKey);
    }

    public function test_smart_job_alert_enforces_opt_out_quiet_hours_and_caps(): void
    {
        Queue::fake();

        $role = JobTitle::query()->create([
            'slug' => 'security-engineer',
            'name_ar' => 'مهندس أمن سيبراني',
            'name_en' => 'Security Engineer',
            'category' => 'software',
            'keywords' => ['cybersecurity', 'siem', 'soc', 'pentest', 'security'],
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $job = JobNews::query()->create([
            'language' => 'en',
            'title' => 'Cybersecurity SOC Engineer',
            'company' => 'Shield KSA',
            'body' => 'SIEM monitoring, pentest, and cloud security operations.',
            'job_title_id' => $role->id,
            'is_remote' => true,
            'is_published' => true,
            'published_at' => now(),
        ]);

        // User 1: opted out
        $optedOut = $this->verifiedUserWithToken(['job_title_id' => $role->id]);
        $this->configureOpenPreference($optedOut, ['enabled' => false]);

        // User 2: inside quiet hours (22:30 local time, quiet is 21:00–09:00)
        $quietUser = $this->verifiedUserWithToken(['job_title_id' => $role->id]);
        $this->configureOpenPreference($quietUser, [
            'enabled' => true,
            'timezone_offset_minutes' => 180, // UTC+3 -> 19:30 UTC = 22:30 Riyadh
            'quiet_hours_start' => '21:00',
            'quiet_hours_end' => '09:00',
        ]);

        // User 3: hit weekly cap (4 active decisions in last 7 days)
        $cappedUser = $this->verifiedUserWithToken(['job_title_id' => $role->id]);
        $this->configureOpenPreference($cappedUser, ['enabled' => true, 'max_per_week' => 2]);
        $now = Carbon::parse('2026-07-17 19:30:00', 'UTC');
        foreach ([2, 4] as $daysAgo) {
            NotificationDecision::query()->create([
                'user_id' => $cappedUser->id,
                'rule_key' => 'daily_tip',
                'template_key' => 'daily_tip',
                'context' => [],
                'idempotency_key' => "daily:{$cappedUser->id}:tip:{$daysAgo}",
                'scheduled_for' => $now->copy()->subDays($daysAgo),
                'status' => 'accepted',
                'queued_at' => $now->copy()->subDays($daysAgo),
                'created_at' => $now->copy()->subDays($daysAgo),
            ]);
        }

        // User 4: eligible (UTC+0 -> 19:30 local, quiet is 21:00–09:00)
        $eligible = $this->verifiedUserWithToken(['job_title_id' => $role->id]);
        $this->configureOpenPreference($eligible, [
            'enabled' => true,
            'timezone_offset_minutes' => 0,
            'quiet_hours_start' => '21:00',
            'quiet_hours_end' => '09:00',
        ]);

        $result = app(SmartJobAlertService::class)->notifyForJob($job, $now);

        $this->assertSame(1, $result['sent']);
        Queue::assertPushed(SendPushNotificationJob::class, 1);
        Queue::assertPushed(SendPushNotificationJob::class, function (SendPushNotificationJob $pushed) use ($eligible, $job): bool {
            return $pushed->userId === $eligible->id
                && $pushed->actionType === 'screen'
                && $pushed->actionUrl === "job-news/{$job->id}?action=match"
                && ($pushed->data['job_id'] ?? null) === (string) $job->id
                && isset($pushed->data['match_percent'])
                && (int) $pushed->data['match_percent'] >= 75;
        });
    }

    public function test_localized_copy_and_mobile_notifications_api_expose_match_percent_and_cta(): void
    {
        Queue::fake();

        $role = JobTitle::query()->create([
            'slug' => 'flutter-developer',
            'name_ar' => 'مطور فلاتر',
            'name_en' => 'Flutter Developer',
            'category' => 'software',
            'keywords' => ['flutter', 'dart', 'mobile', 'ios', 'android'],
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $templates = app(NotificationTemplateService::class);

        // With company vs without company across arbitrary titles and percentages.
        foreach ([
            ['Senior Flutter Developer', 'Aramco Digital', 92],
            ['مطور تطبيقات فلاتر', null, 81],
        ] as [$title, $company, $percent]) {
            $text = $templates->smartJobAlert($title, $company, $percent);

            $arBody = $text->body('ar');
            $enBody = $text->body('en');

            $this->assertStringContainsString("{$percent}%", $arBody);
            $this->assertStringContainsString($title, $arBody);
            $this->assertStringContainsString('فصّل سيرتي لهذه الوظيفة الآن', $arBody);
            $this->assertStringNotContainsString('{', $arBody);

            $this->assertStringContainsString("{$percent}%", $enBody);
            $this->assertStringContainsString($title, $enBody);
            $this->assertStringContainsString('Tailor my CV for this job', $enBody);
            $this->assertStringNotContainsString('{', $enBody);

            if ($company !== null) {
                $this->assertStringContainsString($company, $arBody);
                $this->assertStringContainsString($company, $enBody);
            } else {
                $this->assertStringNotContainsString(' لدى ', $arBody);
                $this->assertStringNotContainsString(' at ', $enBody);
            }
        }

        // End-to-end daily planner -> SendPlannedNotificationJob -> /api/mobile/notifications.
        $user = $this->verifiedUserWithToken(['job_title_id' => $role->id, 'location' => 'Riyadh']);
        Carbon::setTestNow(Carbon::parse('2026-07-17 12:05:00', 'UTC'));

        $this->configureOpenPreference($user, [
            'enabled' => true,
            'language' => 'ar',
            'preferred_time' => '12:00',
            'timezone_offset_minutes' => 0,
            'last_active_at' => now()->subDays(2),
        ]);

        $job = JobNews::query()->create([
            'language' => 'en',
            'title' => 'Senior Flutter Mobile Developer',
            'company' => 'Elm KSA',
            'body' => 'Dart, Flutter, iOS and Android production apps.',
            'job_title_id' => $role->id,
            'city' => 'riyadh',
            'is_published' => true,
            'published_at' => now(),
        ]);

        $planner = app(DailyNotificationPlanner::class);
        $this->assertSame('planned', $planner->planForUser($user));

        $decision = NotificationDecision::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame("job-news/{$job->id}?action=match", $decision->context['action_url']);
        $this->assertGreaterThanOrEqual(75, $decision->context['match_percent']);

        $sentPayload = null;
        $firebase = Mockery::mock(FirebaseNotificationService::class);
        $firebase->shouldReceive('sendToUser')->once()->andReturnUsing(
            function ($u, $title, $body, $data) use (&$sentPayload) {
                $sentPayload = compact('title', 'body', 'data');

                return ['successes' => 1];
            }
        );

        (new SendPlannedNotificationJob($decision->id))->handle($firebase, $templates);

        $this->assertNotNull($sentPayload);
        $this->assertSame("job-news/{$job->id}?action=match", $sentPayload['data']['action_url']);
        $this->assertSame((string) $job->id, $sentPayload['data']['job_id']);
        $this->assertSame((string) $decision->context['match_percent'], $sentPayload['data']['match_percent']);

        // Verify /api/mobile/notifications returns job_id, match_percent, and localized CTA.
        Sanctum::actingAs($user);
        foreach (['ar' => 'فصّل سيرتي لهذه الوظيفة الآن', 'en' => 'Tailor my CV for this job'] as $lang => $cta) {
            $resp = $this->getJson('/api/mobile/notifications', ['X-App-Language' => $lang])->assertOk();
            $item = $resp->json('data.items.0');
            $this->assertSame("job-news/{$job->id}?action=match", $item['action_url']);
            $this->assertSame($job->id, $item['job_id']);
            $this->assertSame($decision->context['match_percent'], $item['match_percent']);
            $this->assertStringContainsString($cta, $item['body']);
        }
    }

    public function test_cv_derived_user_without_declared_job_title_receives_smart_job_alert(): void
    {
        Queue::fake();

        JobTitle::query()->create([
            'slug' => 'devops-engineer',
            'name_ar' => 'مهندس ديف أوبس',
            'name_en' => 'DevOps Engineer',
            'category' => 'software',
            'keywords' => ['devops', 'docker', 'kubernetes', 'ci/cd', 'terraform'],
            'is_active' => true,
            'sort_order' => 1,
        ]);

        // User has NO job_title_id, only a CV analysis targeting DevOps Engineer.
        $user = $this->verifiedUserWithToken(['job_title_id' => null, 'location' => 'Riyadh']);
        $this->configureOpenPreference($user);

        CvAnalysis::query()->create([
            'user_id' => $user->id,
            'target_job_title' => 'DevOps Engineer',
            'input_method' => 'paste',
            'resume_text' => 'Kubernetes Docker Terraform CI/CD',
            'score_total' => 82,
            'grade' => 'B',
            'job_match' => 80,
            'criteria' => [],
            'strengths' => [],
            'weaknesses' => [],
            'keywords_found' => ['docker', 'kubernetes', 'terraform'],
            'keywords_missing' => [],
            'quick_wins' => [],
        ]);

        $job = JobNews::query()->create([
            'language' => 'en',
            'title' => 'DevOps Kubernetes Engineer',
            'company' => 'STC Cloud',
            'body' => 'Manage Docker, Terraform, and CI/CD pipelines in Riyadh.',
            'city' => 'riyadh',
            'is_published' => true,
            'published_at' => now(),
        ]);

        $result = app(SmartJobAlertService::class)->notifyForJob($job, Carbon::parse('2026-07-17 13:00:00', 'UTC'));
        $this->assertSame(1, $result['sent']);
        Queue::assertPushed(SendPushNotificationJob::class, 1);
    }

    private function verifiedUserWithToken(array $overrides = []): User
    {
        $user = User::factory()->create(array_merge([
            'email_verified_at' => now(),
        ], $overrides));

        UserFcmToken::query()->create([
            'user_id' => $user->id,
            'token' => 'fcm-'.Str::random(16),
            'platform' => 'android',
            'is_active' => true,
            'last_seen_at' => now(),
        ]);

        return $user->fresh();
    }

    private function configureOpenPreference(User $user, array $overrides = []): void
    {
        $pref = app(NotificationPreferenceService::class)->forUser($user);
        $pref->forceFill(array_merge([
            'enabled' => true,
            'language' => 'ar',
            'timezone_offset_minutes' => 0,
            'preferred_time' => '12:00',
            'quiet_hours_start' => '01:00',
            'quiet_hours_end' => '02:00',
            'max_per_week' => 4,
            'last_active_at' => now()->subDays(2),
        ], $overrides))->save();
    }
}
