<?php

namespace Tests\Feature;

use App\Jobs\EnrichJobNewsWithGeminiJob;
use App\Models\AppInstall;
use App\Models\EducationWaitlistEntry;
use App\Models\JobNews;
use App\Models\SiteVisit;
use App\Models\SubscriptionWebhookEvent;
use App\Models\User;
use App\Services\Admin\DashboardMetrics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DashboardEnhancementsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_EMAIL = 'admin@sirati.test';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.admin.emails' => [self::ADMIN_EMAIL]]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_jobs_pipeline_metrics_in_dashboard_compute(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');
        config(['gemini_jobs.daily_limit' => 300]);
        Cache::put('gemini_jobs:daily:2026-11-20', 42, now()->endOfDay());

        // 1. Active published, category = software, created + enriched in range
        $j1 = JobNews::create([
            'language' => 'en',
            'title' => 'Senior Backend Engineer',
            'body' => 'Laravel backend role in Riyadh.',
            'category' => 'software',
            'is_published' => true,
            'valid_until' => '2026-12-01',
            'ai_enriched_at' => Carbon::parse('2026-11-18 10:00:00'),
        ]);
        $j1->forceFill(['created_at' => Carbon::parse('2026-11-18 09:00:00')])->saveQuietly();

        // 2. Active published, category = general, created in range, not enriched
        $j2 = JobNews::create([
            'language' => 'ar',
            'title' => 'وظيفة إدارية عامة',
            'body' => 'تفاصيل الوظيفة العامة.',
            'category' => 'general',
            'is_published' => true,
            'valid_until' => null,
            'ai_enriched_at' => null,
        ]);
        $j2->forceFill(['created_at' => Carbon::parse('2026-11-19 08:00:00')])->saveQuietly();

        // 3. Active published, category = null, created outside range, enriched outside range
        $j3 = JobNews::create([
            'language' => 'ar',
            'title' => 'موظف استقبال',
            'body' => 'استقبال العملاء في الرياض.',
            'category' => null,
            'is_published' => true,
            'valid_until' => '2026-11-20',
            'ai_enriched_at' => Carbon::parse('2026-11-01 10:00:00'),
        ]);
        $j3->forceFill(['created_at' => Carbon::parse('2026-11-01 09:00:00')])->saveQuietly();

        // 4. Expired published job (must NOT count in active_published)
        $j4 = JobNews::create([
            'language' => 'en',
            'title' => 'Expired Role',
            'body' => 'Expired listing.',
            'category' => 'general',
            'is_published' => true,
            'valid_until' => '2026-11-19',
            'ai_enriched_at' => null,
        ]);
        $j4->forceFill(['created_at' => Carbon::parse('2026-11-10 09:00:00')])->saveQuietly();

        // 5. Gemini-rejected non-job (enriched in range, unpublished)
        $j5 = JobNews::create([
            'language' => 'ar',
            'title' => 'دورة تدريبية مجانية',
            'body' => 'سجل الآن في الدورة.',
            'category' => 'general',
            'is_published' => false,
            'ai_enriched_at' => Carbon::parse('2026-11-19 15:00:00'),
        ]);
        $j5->forceFill(['created_at' => Carbon::parse('2026-11-19 14:00:00')])->saveQuietly();

        $metrics = app(DashboardMetrics::class)->compute('7d', now());
        $pipeline = $metrics['jobs_pipeline'];

        $this->assertTrue($pipeline['available']);
        $this->assertSame(3, $pipeline['imported_in_range']); // j1, j2, j5
        $this->assertSame(3, $pipeline['active_published']); // j1, j2, j3
        $this->assertSame(2, $pipeline['gemini_enriched_in_range']); // j1, j5
        $this->assertSame(3, $pipeline['gemini_enriched_total']); // j1, j3, j5
        $this->assertSame(1, $pipeline['gemini_rejected_total']); // j5
        // 2 of 3 active_published have category 'general' or NULL => 66.7%
        $this->assertEqualsWithDelta(66.7, $pipeline['general_share'], 0.01);
        $this->assertSame(42, $pipeline['daily_budget_used']);
        $this->assertSame(300, $pipeline['daily_budget_limit']);
    }

    public function test_jobs_pipeline_general_share_is_null_when_no_active_jobs(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');

        $metrics = app(DashboardMetrics::class)->compute('7d', now());
        $pipeline = $metrics['jobs_pipeline'];

        $this->assertTrue($pipeline['available']);
        $this->assertSame(0, $pipeline['active_published']);
        $this->assertNull($pipeline['general_share']);
    }

    public function test_conversion_funnel_computes_ordered_steps_rates_and_widths(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');

        // 4 visits
        for ($i = 0; $i < 4; $i++) {
            SiteVisit::create([
                'path' => '/',
                'locale' => 'ar',
                'device_type' => 'ios',
                'visitor_hash' => hash('sha256', "v-{$i}"),
                'created_at' => now()->subHours(2),
            ]);
        }

        // 2 app downloads
        AppInstall::forceCreate(['install_id' => 'f-ios-1', 'platform' => 'ios', 'created_at' => now()->subHours(2)]);
        AppInstall::forceCreate(['install_id' => 'f-and-1', 'platform' => 'android', 'created_at' => now()->subHours(2)]);

        // 2 new users in range; 1 active user (with CV analysis); 1 paying user
        $u1 = User::factory()->create(['created_at' => now()->subHours(2)]);
        User::factory()->create(['created_at' => now()->subHours(2)]);

        DB::table('cv_analyses')->insert([
            'user_id' => $u1->id,
            'target_job_title' => 'Backend Developer',
            'resume_text' => 'Resume',
            'score_total' => 82,
            'grade' => 'A',
            'job_match' => 80,
            'criteria' => '[]',
            'strengths' => '[]',
            'weaknesses' => '[]',
            'keywords_found' => '[]',
            'keywords_missing' => '[]',
            'quick_wins' => '[]',
            'ai_status' => 'completed',
            'created_at' => now()->subHour(),
            'updated_at' => now()->subHour(),
        ]);

        SubscriptionWebhookEvent::forceCreate([
            'event_id' => 'evt-funnel-paid',
            'event_type' => 'INITIAL_PURCHASE',
            'app_user_id' => (string) $u1->id,
            'payload' => ['event' => ['type' => 'INITIAL_PURCHASE', 'period_type' => 'NORMAL', 'environment' => 'PRODUCTION']],
            'processed_at' => now()->subMinutes(30),
            'created_at' => now()->subMinutes(30),
        ]);

        $metrics = app(DashboardMetrics::class)->compute('today', now());
        $funnel = $metrics['funnel'];

        $this->assertCount(5, $funnel);
        $this->assertSame(['visits', 'downloads', 'new_users', 'active_users', 'paying_users'], array_column($funnel, 'key'));

        // visits: 4, step_rate null, width 100.0
        $this->assertSame(4, $funnel[0]['value']);
        $this->assertNull($funnel[0]['step_rate']);
        $this->assertSame(100.0, $funnel[0]['width_pct']);

        // downloads: 2 / 4 = 50.0%, width 50.0
        $this->assertSame(2, $funnel[1]['value']);
        $this->assertSame(50.0, $funnel[1]['step_rate']);
        $this->assertSame(50.0, $funnel[1]['width_pct']);

        // new_users: 2 / 2 = 100.0%, width 50.0
        $this->assertSame(2, $funnel[2]['value']);
        $this->assertSame(100.0, $funnel[2]['step_rate']);
        $this->assertSame(50.0, $funnel[2]['width_pct']);

        // active_users: 1 / 2 = 50.0%, width 25.0
        $this->assertSame(1, $funnel[3]['value']);
        $this->assertSame(50.0, $funnel[3]['step_rate']);
        $this->assertSame(25.0, $funnel[3]['width_pct']);

        // paying_users: 1 / 1 = 100.0%, width 25.0
        $this->assertSame(1, $funnel[4]['value']);
        $this->assertSame(100.0, $funnel[4]['step_rate']);
        $this->assertSame(25.0, $funnel[4]['width_pct']);
    }

    public function test_conversion_funnel_handles_zero_visits_cleanly(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');
        User::factory()->create(['created_at' => now()->subHour()]);

        $metrics = app(DashboardMetrics::class)->compute('today', now());
        $funnel = $metrics['funnel'];

        $this->assertCount(5, $funnel);
        // Visits = 0, Downloads = 0, New users = 1 => max is 1, so new_users width is 100.0 and step_rate is null (prev = 0)
        $this->assertSame(0, $funnel[0]['value']);
        $this->assertSame(0.0, $funnel[0]['width_pct']);
        $this->assertNull($funnel[1]['step_rate']);
        $this->assertSame(1, $funnel[2]['value']);
        $this->assertNull($funnel[2]['step_rate']);
        $this->assertSame(100.0, $funnel[2]['width_pct']);
    }

    public function test_metrics_json_enforces_admin_access_and_returns_expected_payload(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');
        $admin = User::factory()->create(['email' => self::ADMIN_EMAIL]);
        $member = User::factory()->create(['email' => 'member@sirati.test']);

        // Guest redirected to login
        $this->get(route('admin.metrics.json'))->assertRedirect(route('login'));

        // Non-admin receives 403
        $this->actingAs($member)
            ->get(route('admin.metrics.json'))
            ->assertForbidden();

        // Admin receives 200 JSON with full schema
        $response = $this->actingAs($admin)
            ->getJson(route('admin.metrics.json', ['range' => 'today', 'refresh' => 1]));

        $response->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('range', 'today')
            ->assertJsonStructure([
                'range',
                'generated_at',
                'updated_ago',
                'metrics' => [
                    'active_users',
                    'new_users',
                    'cv_analyses',
                    'generated_cvs',
                    'job_matches',
                    'premium_users',
                    'app_downloads',
                    'site_visits',
                    'paid_users',
                    'paid_total_users',
                    'paid_conversion_rate',
                    'education_waitlist',
                    'jobs_enriched_in_range',
                    'queue_pending',
                    'queue_failed',
                ],
            ]);

        $this->assertSame(2, $response->json('metrics.new_users'));

        // Seed another user: cached response keeps 2, refresh=1 recomputes to 3.
        User::factory()->create(['email' => 'fresh@sirati.test']);
        $this->actingAs($admin)
            ->getJson(route('admin.metrics.json', ['range' => 'today']))
            ->assertOk()
            ->assertJsonPath('metrics.new_users', 2);

        $this->actingAs($admin)
            ->getJson(route('admin.metrics.json', ['range' => 'today', 'refresh' => 1]))
            ->assertOk()
            ->assertJsonPath('metrics.new_users', 3);

        // Non-string query parameters must not cause TypeError
        $this->actingAs($admin)
            ->get('/admin/metrics.json?range[]=today&from[]=2026-11-01&to[]=2026-11-10')
            ->assertOk();
    }

    public function test_enrich_gemini_endpoint_enforces_access_and_dispatches_eligible_jobs_up_to_limit(): void
    {
        Queue::fake();

        $admin = User::factory()->create(['email' => self::ADMIN_EMAIL]);
        $member = User::factory()->create(['email' => 'member@sirati.test']);

        // Guest redirected, non-admin 403
        $this->post(route('admin.jobs.enrich-gemini'))->assertRedirect(route('login'));
        $this->actingAs($member)->post(route('admin.jobs.enrich-gemini'))->assertForbidden();

        // Not configured -> error flash, 0 dispatched
        config(['gemini_jobs.enabled' => true, 'gemini_jobs.api_key' => '']);
        $this->actingAs($admin)
            ->from(route('admin.index'))
            ->post(route('admin.jobs.enrich-gemini'))
            ->assertRedirect(route('admin.index'))
            ->assertSessionHas('error');
        Queue::assertNothingPushed();

        // Configured with budget -> seed 18 eligible Telegram jobs + 2 structured Workable jobs + 1 already enriched + 1 draft
        config(['gemini_jobs.enabled' => true, 'gemini_jobs.api_key' => 'AIza-test-key', 'gemini_jobs.daily_limit' => 250]);
        Cache::forget('gemini_jobs:daily:'.now()->toDateString());
        Cache::put(DashboardMetrics::cacheKey('7d'), ['cached' => true], 60);

        for ($i = 1; $i <= 18; $i++) {
            JobNews::create([
                'language' => 'ar',
                'title' => "وظيفة تيليجرام {$i}",
                'body' => "تفاصيل الوظيفة رقم {$i} في الرياض.",
                'external_source' => 'telegram_saudi_jobs',
                'is_published' => true,
                'published_at' => now()->subMinutes($i),
                'ai_enriched_at' => null,
            ]);
        }

        // Structured ATS job with clean title -> shouldEnrich() returns false
        $structured = JobNews::create([
            'language' => 'en',
            'title' => 'Senior Software Engineer',
            'body' => 'Build distributed backend services in Riyadh.',
            'external_source' => 'workable',
            'is_published' => true,
            'published_at' => now(),
            'ai_enriched_at' => null,
        ]);

        // Already enriched -> excluded by query
        $alreadyEnriched = JobNews::create([
            'language' => 'ar',
            'title' => 'محاسب مالي',
            'body' => 'وظيفة محاسب.',
            'external_source' => 'telegram_saudi_jobs',
            'is_published' => true,
            'published_at' => now(),
            'ai_enriched_at' => now()->subHour(),
        ]);

        // Unpublished -> excluded by query
        $unpublished = JobNews::create([
            'language' => 'ar',
            'title' => 'مسودة وظيفة',
            'body' => 'مسودة.',
            'external_source' => 'telegram_saudi_jobs',
            'is_published' => false,
            'published_at' => now(),
            'ai_enriched_at' => null,
        ]);

        $this->actingAs($admin)
            ->from(route('admin.index'))
            ->post(route('admin.jobs.enrich-gemini'))
            ->assertRedirect(route('admin.index'))
            ->assertSessionHas('status', 'Queued 15 job(s) for Gemini enrichment.');

        Queue::assertPushed(EnrichJobNewsWithGeminiJob::class, 15);
        Queue::assertNotPushed(
            EnrichJobNewsWithGeminiJob::class,
            fn (EnrichJobNewsWithGeminiJob $job) => in_array($job->jobNewsId, [$structured->id, $alreadyEnriched->id, $unpublished->id], true)
        );
        $this->assertFalse(Cache::has(DashboardMetrics::cacheKey('7d')));

        // Exhausted daily budget -> error flash, no additional jobs dispatched
        Cache::put('gemini_jobs:daily:'.now()->toDateString(), 250, now()->endOfDay());
        $this->actingAs($admin)
            ->from(route('admin.index'))
            ->post(route('admin.jobs.enrich-gemini'))
            ->assertRedirect(route('admin.index'))
            ->assertSessionHas('error');
        Queue::assertPushed(EnrichJobNewsWithGeminiJob::class, 15);
    }

    public function test_education_waitlist_passes_top_six_non_empty_regions(): void
    {
        $admin = User::factory()->create(['email' => self::ADMIN_EMAIL]);

        $regionCounts = [
            'Riyadh' => 5,
            'Jeddah' => 4,
            'Dammam' => 3,
            'Makkah' => 2,
            'Madinah' => 2,
            'Khobar' => 2,
            'Abha' => 1,
        ];

        $counter = 0;
        foreach ($regionCounts as $region => $count) {
            for ($i = 0; $i < $count; $i++) {
                $counter++;
                EducationWaitlistEntry::create([
                    'name' => "User {$counter}",
                    'email' => "waitlist{$counter}@sirati.test",
                    'region' => $region,
                    'platform' => 'ios',
                ]);
            }
        }

        // Null and empty regions must be excluded from topRegions
        EducationWaitlistEntry::create([
            'name' => 'No Region',
            'email' => 'noregion@sirati.test',
            'region' => null,
            'platform' => 'android',
        ]);
        EducationWaitlistEntry::create([
            'name' => 'Empty Region',
            'email' => 'emptyregion@sirati.test',
            'region' => '',
            'platform' => 'android',
        ]);

        $response = $this->actingAs($admin)
            ->get(route('admin.education-waitlist.index'))
            ->assertOk()
            ->assertViewHas('topRegions');

        $topRegions = $response->viewData('topRegions');
        $this->assertCount(6, $topRegions);
        $this->assertSame('Riyadh', $topRegions[0]['region']);
        $this->assertSame(5, $topRegions[0]['total']);
        $this->assertSame('Jeddah', $topRegions[1]['region']);
        $this->assertSame(4, $topRegions[1]['total']);
        $this->assertSame('Dammam', $topRegions[2]['region']);
        $this->assertSame(3, $topRegions[2]['total']);

        $names = collect($topRegions)->pluck('region')->all();
        $this->assertNotContains('Abha', $names);
        $this->assertNotContains('', $names);
        $this->assertNotContains(null, $names);
    }

    public function test_enrich_gemini_is_not_starved_by_more_than_45_newer_structured_ats_jobs(): void
    {
        Queue::fake();

        $admin = User::factory()->create(['email' => self::ADMIN_EMAIL]);
        config(['gemini_jobs.enabled' => true, 'gemini_jobs.api_key' => 'AIza-test-key', 'gemini_jobs.daily_limit' => 250]);
        Cache::forget('gemini_jobs:daily:'.now()->toDateString());

        // 50 newer structured ATS jobs that shouldEnrich() skips
        for ($i = 1; $i <= 50; $i++) {
            JobNews::create([
                'language' => 'en',
                'title' => "Senior Backend Engineer {$i}",
                'body' => 'Build distributed services in Riyadh.',
                'external_source' => 'workable',
                'is_published' => true,
                'published_at' => now()->subMinutes($i),
                'ai_enriched_at' => null,
            ]);
        }

        // 2 older eligible Telegram jobs behind the 50 skipped ATS jobs
        $older1 = JobNews::create([
            'language' => 'ar',
            'title' => 'وظيفة تيليجرام قديمة 1',
            'body' => 'مطلوب مهندس في الرياض.',
            'external_source' => 'telegram_saudi_jobs',
            'is_published' => true,
            'published_at' => now()->subHours(5),
            'ai_enriched_at' => null,
        ]);
        $older2 = JobNews::create([
            'language' => 'ar',
            'title' => 'وظيفة تيليجرام قديمة 2',
            'body' => 'مطلوب محاسب في جدة.',
            'external_source' => 'telegram_saudi_jobs',
            'is_published' => true,
            'published_at' => now()->subHours(6),
            'ai_enriched_at' => null,
        ]);

        $this->actingAs($admin)
            ->from(route('admin.index'))
            ->post(route('admin.jobs.enrich-gemini'))
            ->assertRedirect(route('admin.index'))
            ->assertSessionHas('status', 'Queued 2 job(s) for Gemini enrichment.');

        Queue::assertPushed(EnrichJobNewsWithGeminiJob::class, 2);
        Queue::assertPushed(EnrichJobNewsWithGeminiJob::class, fn (EnrichJobNewsWithGeminiJob $j) => $j->jobNewsId === $older1->id);
        Queue::assertPushed(EnrichJobNewsWithGeminiJob::class, fn (EnrichJobNewsWithGeminiJob $j) => $j->jobNewsId === $older2->id);
    }

    public function test_enrich_gemini_respects_partial_daily_budget_and_double_click_dedup(): void
    {
        Queue::fake();

        $admin = User::factory()->create(['email' => self::ADMIN_EMAIL]);
        config(['gemini_jobs.enabled' => true, 'gemini_jobs.api_key' => 'AIza-test-key', 'gemini_jobs.daily_limit' => 250]);
        // Only 4 slots remaining today
        Cache::put('gemini_jobs:daily:'.now()->toDateString(), 246, now()->endOfDay());

        $ids = [];
        for ($i = 1; $i <= 4; $i++) {
            $ids[] = JobNews::create([
                'language' => 'ar',
                'title' => "وظيفة ميزانية جزئية {$i}",
                'body' => 'تفاصيل الوظيفة.',
                'external_source' => 'telegram_saudi_jobs',
                'is_published' => true,
                'published_at' => now()->subMinutes($i),
                'ai_enriched_at' => null,
            ])->id;
        }
        // Add 3 extra eligible jobs to prove remainingDailyBudget (4) caps the batch
        for ($i = 5; $i <= 7; $i++) {
            JobNews::create([
                'language' => 'ar',
                'title' => "وظيفة إضافية {$i}",
                'body' => 'تفاصيل الوظيفة.',
                'external_source' => 'telegram_saudi_jobs',
                'is_published' => true,
                'published_at' => now()->subMinutes($i),
                'ai_enriched_at' => null,
            ]);
        }

        // First click queues exactly 4 (remaining budget)
        $this->actingAs($admin)
            ->from(route('admin.index'))
            ->post(route('admin.jobs.enrich-gemini'))
            ->assertRedirect(route('admin.index'))
            ->assertSessionHas('status', 'Queued 4 job(s) for Gemini enrichment.');

        Queue::assertPushed(EnrichJobNewsWithGeminiJob::class, 4);

        // Rapid second click must NOT re-queue the first 4 IDs (only the remaining 3 unqueued ones)
        $this->actingAs($admin)
            ->from(route('admin.index'))
            ->post(route('admin.jobs.enrich-gemini'))
            ->assertRedirect(route('admin.index'))
            ->assertSessionHas('status', 'Queued 3 job(s) for Gemini enrichment.');

        Queue::assertPushed(EnrichJobNewsWithGeminiJob::class, 7);
        foreach ($ids as $id) {
            $pushedForId = Queue::pushed(EnrichJobNewsWithGeminiJob::class, fn (EnrichJobNewsWithGeminiJob $j) => $j->jobNewsId === $id);
            $this->assertCount(1, $pushedForId, "Job {$id} must only be dispatched once on double-click.");
        }
    }

    public function test_overview_renders_mobile_nav_command_palette_custom_range_dialog_and_op_strip(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');
        $admin = User::factory()->create(['email' => self::ADMIN_EMAIL]);

        $this->actingAs($admin)
            ->get(route('admin.index', ['refresh' => 1]))
            ->assertOk()
            ->assertSee('class="admin-bottom-nav"', false)
            ->assertSee('aria-current="page"', false)
            ->assertSee('id="admin-command-palette"', false)
            ->assertSee('role="combobox"', false)
            ->assertSee('aria-activedescendant=""', false)
            ->assertSee('id="cmd-opt-0"', false)
            ->assertSee('data-cmd-open', false)
            ->assertSee('id="admin-custom-range-dialog"', false)
            ->assertSee('data-custom-range-open', false)
            ->assertSee('class="op-strip"', false)
            ->assertSee('class="op-cell', false)
            ->assertSee('class="live-dot"', false)
            ->assertSee('data-live-updated-text', false);
    }

    public function test_attention_strip_is_hidden_when_healthy_and_shown_when_alerts_exist(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');
        $admin = User::factory()->create(['email' => self::ADMIN_EMAIL]);

        config(['gemini_jobs.daily_limit' => 200]);
        Cache::put('gemini_jobs:daily:2026-11-20', 20, now()->endOfDay());

        // Healthy baseline: 0 failed jobs, 10% Gemini budget, 0% pipeline failure -> zero-noise (no attention strip)
        $this->actingAs($admin)
            ->get(route('admin.index', ['refresh' => 1]))
            ->assertOk()
            ->assertDontSee('class="attention-strip"', false);

        // 1. Failed queue job triggers danger attention alert
        DB::table('failed_jobs')->insert([
            'uuid' => '11111111-2222-3333-4444-555555555555',
            'connection' => 'database',
            'queue' => 'default',
            'payload' => '{}',
            'exception' => 'RuntimeException: simulated failure',
            'failed_at' => now()->subMinutes(5),
        ]);

        $this->actingAs($admin)
            ->get(route('admin.index', ['refresh' => 1]))
            ->assertOk()
            ->assertSee('class="attention-strip"', false)
            ->assertSee('1 failed queue job(s) need attention')
            ->assertSee('Inspect health');

        // Clear failed jobs and verify budget boundary: 89% (178/200) stays hidden, 90% (180/200) triggers alert
        DB::table('failed_jobs')->delete();
        Cache::put('gemini_jobs:daily:2026-11-20', 178, now()->endOfDay()); // 89%
        $this->actingAs($admin)
            ->get(route('admin.index', ['refresh' => 1]))
            ->assertOk()
            ->assertDontSee('class="attention-strip"', false);

        Cache::put('gemini_jobs:daily:2026-11-20', 180, now()->endOfDay()); // exactly 90%
        $this->actingAs($admin)
            ->get(route('admin.index', ['refresh' => 1]))
            ->assertOk()
            ->assertSee('class="attention-strip"', false)
            ->assertSee('Daily Gemini jobs budget at 90%')
            ->assertSee('Review jobs')
            ->assertDontSee('failed queue job(s) need attention');

        // Lower budget back to healthy and verify CV pipeline failure threshold: exactly 5.0% (1/20) stays hidden
        Cache::put('gemini_jobs:daily:2026-11-20', 10, now()->endOfDay());
        for ($i = 0; $i < 19; $i++) {
            DB::table('cv_analyses')->insert([
                'user_id' => $admin->id,
                'target_job_title' => 'Engineer',
                'resume_text' => 'Resume',
                'score_total' => 70,
                'grade' => 'B',
                'job_match' => 70,
                'criteria' => '[]',
                'strengths' => '[]',
                'weaknesses' => '[]',
                'keywords_found' => '[]',
                'keywords_missing' => '[]',
                'quick_wins' => '[]',
                'ai_status' => 'completed',
                'created_at' => now()->subHour(),
                'updated_at' => now()->subHour(),
            ]);
        }
        DB::table('cv_analyses')->insert([
            'user_id' => $admin->id,
            'target_job_title' => 'Engineer',
            'resume_text' => 'Resume',
            'score_total' => 70,
            'grade' => 'B',
            'job_match' => 70,
            'criteria' => '[]',
            'strengths' => '[]',
            'weaknesses' => '[]',
            'keywords_found' => '[]',
            'keywords_missing' => '[]',
            'quick_wins' => '[]',
            'ai_status' => 'failed',
            'created_at' => now()->subHour(),
            'updated_at' => now()->subHour(),
        ]);

        // Exactly 5.0% failure rate must NOT trigger (> 5% rule)
        $this->actingAs($admin)
            ->get(route('admin.index', ['refresh' => 1]))
            ->assertOk()
            ->assertDontSee('class="attention-strip"', false);

        // Second failure pushes rate above 5% (2/21 = 9.5%) -> triggers warning alert
        DB::table('cv_analyses')->insert([
            'user_id' => $admin->id,
            'target_job_title' => 'Engineer',
            'resume_text' => 'Resume',
            'score_total' => 70,
            'grade' => 'B',
            'job_match' => 70,
            'criteria' => '[]',
            'strengths' => '[]',
            'weaknesses' => '[]',
            'keywords_found' => '[]',
            'keywords_missing' => '[]',
            'quick_wins' => '[]',
            'ai_status' => 'failed',
            'created_at' => now()->subHour(),
            'updated_at' => now()->subHour(),
        ]);

        $this->actingAs($admin)
            ->get(route('admin.index', ['refresh' => 1]))
            ->assertOk()
            ->assertSee('class="attention-strip"', false)
            ->assertSee('CV pipeline failure rate is 9.5%')
            ->assertSee('Check pipeline');
    }
}
