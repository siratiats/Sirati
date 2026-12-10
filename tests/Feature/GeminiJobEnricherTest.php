<?php

namespace Tests\Feature;

use App\Jobs\EnrichJobNewsWithGeminiJob;
use App\Models\AiCallLog;
use App\Models\JobNews;
use App\Models\JobTitle;
use App\Services\AtsScoringService;
use App\Services\Jobs\GeminiJobEnricherService;
use App\Services\Jobs\SaudiJobAggregatorService;
use App\Services\Notifications\SmartJobAlertService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use ReflectionMethod;
use Tests\TestCase;

class GeminiJobEnricherTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'gemini_jobs.enabled' => true,
            'gemini_jobs.api_key' => 'test-gemini-key',
            'gemini_jobs.model' => 'gemini-2.5-flash-lite',
        ]);
    }

    public function test_hybrid_gate_enriches_telegram_and_skips_clean_structured_ats_feeds(): void
    {
        $enricher = app(GeminiJobEnricherService::class);

        $telegramJob = new JobNews([
            'title' => 'مهندس برمجيات - الرياض',
            'body' => 'مطلوب مهندس برمجيات للعمل في الرياض.',
            'external_source' => 'telegram_saudi_jobs',
        ]);
        $this->assertTrue($enricher->shouldEnrich($telegramJob));

        $cleanGreenhouse = new JobNews([
            'title' => 'Senior Backend Engineer',
            'body' => 'Build scalable APIs for our Riyadh engineering team.',
            'external_source' => 'greenhouse',
        ]);
        $this->assertFalse($enricher->shouldEnrich($cleanGreenhouse));

        // Even structured feeds get enriched if their title is invalid/messy.
        $messyGreenhouse = new JobNews([
            'title' => '2026-12-08',
            'body' => 'Senior Backend Engineer in Riyadh.',
            'external_source' => 'greenhouse',
        ]);
        $this->assertTrue($enricher->shouldEnrich($messyGreenhouse));

        // Already enriched jobs are never processed twice.
        $alreadyDone = new JobNews([
            'title' => 'مهندس برمجيات',
            'body' => 'تفاصيل الوظيفة',
            'external_source' => 'telegram_saudi_jobs',
            'ai_enriched_at' => now(),
        ]);
        $this->assertFalse($enricher->shouldEnrich($alreadyDone));
    }

    public function test_enrich_job_updates_title_description_company_city_and_logs_ai_call(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'is_job' => true,
                                'title' => 'مهندس برمجيات أول (Laravel)',
                                'description' => "مطلوب مهندس برمجيات أول للعمل في الرياض.\n- خبرة 4 سنوات في Laravel وMySQL.\n- دوام كامل وتأمين طبي.",
                                'company' => 'شركة تقنية المستقبل',
                                'city' => 'الرياض',
                            ], JSON_UNESCAPED_UNICODE),
                        ]],
                    ],
                ]],
                'usageMetadata' => [
                    'promptTokenCount' => 420,
                    'candidatesTokenCount' => 110,
                ],
            ], 200),
        ]);

        $job = JobNews::create([
            'language' => 'ar',
            'title' => 'عاجل | فرصة وظيفية في التقنية',
            'location' => 'المملكة العربية السعودية',
            'body' => '🔥 عاجل شركة تقنية المستقبل تطلب مطور Laravel خبرة 4 سنوات بالرياض #وظائف_الرياض #تقنية',
            'apply_url' => 'https://example.com/apply/123',
            'is_published' => true,
            'source' => 'direct',
            'external_source' => 'telegram_tech',
            'external_id' => 'tg-100',
        ]);

        $updated = app(GeminiJobEnricherService::class)->enrichJob($job);

        $this->assertTrue($updated);
        $job->refresh();
        $this->assertSame('مهندس برمجيات أول (Laravel)', $job->title);
        $this->assertStringContainsString('خبرة 4 سنوات في Laravel', $job->body);
        $this->assertSame('شركة تقنية المستقبل', $job->company);
        $this->assertSame('الرياض', $job->location);
        $this->assertSame('https://example.com/apply/123', $job->apply_url);
        $this->assertNotNull($job->ai_enriched_at);

        $this->assertDatabaseHas('ai_call_logs', [
            'operation' => 'job_enrich',
            'provider' => 'gemini',
            'model' => 'gemini-2.5-flash-lite',
            'input_tokens' => 420,
            'output_tokens' => 110,
        ]);
    }

    public function test_enrich_job_unpublishes_non_jobs_and_rejects_date_titles_from_ai(): void
    {
        Http::fakeSequence()
            ->push([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode([
                        'is_job' => false,
                        'title' => 'دورة تدريبية',
                        'description' => 'دورة مجانية عن كتابة السيرة الذاتية.',
                    ], JSON_UNESCAPED_UNICODE)]]],
                ]],
            ], 200)
            ->push([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode([
                        'is_job' => true,
                        'title' => '2026-12-08',
                        'description' => 'وصف منسق وواضح للوظيفة في جدة مع خبرة سنتين.',
                    ], JSON_UNESCAPED_UNICODE)]]],
                ]],
            ], 200);

        $coursePost = JobNews::create([
            'language' => 'ar',
            'title' => 'فرصة تطوير مهني',
            'body' => 'انضم لدورة تدريبية مجانية هذا الأسبوع.',
            'is_published' => true,
            'source' => 'direct',
            'external_source' => 'telegram_misc',
            'external_id' => 'tg-200',
        ]);

        $validJob = JobNews::create([
            'language' => 'ar',
            'title' => 'محاسب عام - جدة',
            'body' => 'مطلوب محاسب عام في جدة خبرة سنتين.',
            'is_published' => true,
            'source' => 'direct',
            'external_source' => 'telegram_misc',
            'external_id' => 'tg-201',
        ]);

        $enricher = app(GeminiJobEnricherService::class);
        $enricher->enrichJob($coursePost);
        $enricher->enrichJob($validJob);

        $coursePost->refresh();
        $validJob->refresh();

        $this->assertFalse($coursePost->is_published);
        $this->assertNotNull($coursePost->ai_enriched_at);

        // Date title from AI must be rejected, preserving original valid title.
        $this->assertSame('محاسب عام - جدة', $validJob->title);
        $this->assertSame('وصف منسق وواضح للوظيفة في جدة مع خبرة سنتين.', $validJob->body);
    }

    public function test_aggregator_dispatches_enrichment_job_only_for_hybrid_eligible_feeds(): void
    {
        Queue::fake();

        $aggregator = app(SaudiJobAggregatorService::class);
        $persist = new ReflectionMethod($aggregator, 'persistAggregatedJob');
        $persist->setAccessible(true);

        $base = [
            'language' => 'ar',
            'company' => 'شركة مثال',
            'location' => 'الرياض',
            'body' => 'تفاصيل الوظيفة الكاملة.',
            'url' => 'https://example.com/job/1',
            'apply_url' => 'https://example.com/job/1',
            'apply_email' => null,
            'published_at' => now(),
            'valid_from' => now()->toDateString(),
            'valid_until' => now()->addDays(14)->toDateString(),
            'is_published' => true,
            'source' => 'direct',
            'job_title_id' => null,
            'category' => null,
            'city' => 'الرياض',
            'is_remote' => false,
        ];

        // Structured Greenhouse job with clean title -> NO Gemini job dispatched
        $persist->invoke($aggregator, array_merge($base, [
            'title' => 'Senior Product Manager',
            'external_source' => 'greenhouse',
            'external_id' => 'gh-1',
        ]));

        Queue::assertNotPushed(EnrichJobNewsWithGeminiJob::class);

        // Telegram job -> Gemini job dispatched
        $persist->invoke($aggregator, array_merge($base, [
            'title' => 'مهندس بيانات - الرياض',
            'external_source' => 'telegram_saudi',
            'external_id' => 'tg-1',
        ]));

        Queue::assertPushed(EnrichJobNewsWithGeminiJob::class, 1);
    }

    public function test_enrich_command_respects_hybrid_gate_and_missing_key(): void
    {
        config(['gemini_jobs.api_key' => '']);

        $this->artisan('jobs:enrich-gemini --limit=5')
            ->assertFailed();
    }

    public function test_enrich_job_persists_gemini_canonical_category_when_matcher_falls_back_to_general(): void
    {
        $capturedPayload = null;

        Http::fake([
            'generativelanguage.googleapis.com/*' => function (Request $request) use (&$capturedPayload) {
                $capturedPayload = $request->data();

                return Http::response([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => json_encode([
                            'is_job' => true,
                            'title' => 'أخصائي عناية فائقة',
                            'description' => 'فرصة عمل في قسم العناية المركزة بمستشفى خاص في مدينة جدة بدوام كامل.',
                            'company' => 'مستشفى النور',
                            'city' => 'جدة',
                            'category' => 'healthcare',
                        ], JSON_UNESCAPED_UNICODE)]]],
                    ]],
                ], 200);
            },
        ]);

        $job = JobNews::create([
            'language' => 'ar',
            'title' => 'فرصة عاجلة',
            'location' => 'المملكة العربية السعودية',
            'body' => 'مطلوب كوادر للعمل في قسم العناية الفائقة بمستشفى النور بجدة.',
            'apply_url' => 'https://example.com/apply/health-1',
            'is_published' => true,
            'source' => 'direct',
            'external_source' => 'telegram_health',
            'external_id' => 'tg-health-1',
            'category' => 'general',
        ]);

        $updated = app(GeminiJobEnricherService::class)->enrichJob($job);

        $this->assertTrue($updated);
        $job->refresh();
        $this->assertNull($job->job_title_id);
        $this->assertSame('healthcare', $job->category);
        $this->assertNotNull($capturedPayload);
        $schemaEnum = $capturedPayload['generationConfig']['responseSchema']['properties']['category']['enum'] ?? null;
        $this->assertSame(array_keys(AtsScoringService::jobKeywords()), $schemaEnum);
    }

    public function test_enrich_job_ignores_invalid_gemini_category_and_preserves_taxonomy_category_on_exact_match(): void
    {
        $softwareTitle = JobTitle::create([
            'slug' => 'software-engineer',
            'name_ar' => 'مهندس برمجيات',
            'name_en' => 'Software Engineer',
            'category' => 'software',
            'keywords' => ['مهندس برمجيات', 'software engineer'],
            'is_active' => true,
            'sort_order' => 1,
        ]);

        Http::fakeSequence()
            ->push([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode([
                        'is_job' => true,
                        'title' => 'مهندس برمجيات أول',
                        'description' => 'مطلوب مهندس برمجيات للعمل على تطوير الأنظمة في الرياض.',
                        'company' => 'شركة التقنية',
                        'city' => 'الرياض',
                        'category' => 'engineering', // Gemini disagrees with taxonomy title
                    ], JSON_UNESCAPED_UNICODE)]]],
                ]],
            ], 200)
            ->push([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode([
                        'is_job' => true,
                        'title' => 'مشرف خدمات ميدانية',
                        'description' => 'مطلوب مشرف خدمات ميدانية للعمل في الدمام بدوام كامل.',
                        'company' => null,
                        'city' => 'الدمام',
                        'category' => 'not_a_real_category',
                    ], JSON_UNESCAPED_UNICODE)]]],
                ]],
            ], 200);

        $matchedJob = JobNews::create([
            'language' => 'ar',
            'title' => 'عاجل | فرصة تقنية',
            'body' => 'شركة التقنية تطلب مهندس برمجيات في الرياض.',
            'is_published' => true,
            'source' => 'direct',
            'external_source' => 'telegram_tech',
            'external_id' => 'tg-tax-1',
        ]);

        $unknownCategoryJob = JobNews::create([
            'language' => 'ar',
            'title' => 'إعلان وظيفي',
            'body' => 'مطلوب مشرف خدمات ميدانية للعمل في الدمام.',
            'is_published' => true,
            'source' => 'direct',
            'external_source' => 'telegram_misc',
            'external_id' => 'tg-tax-2',
        ]);

        $enricher = app(GeminiJobEnricherService::class);
        $this->assertTrue($enricher->enrichJob($matchedJob));
        $this->assertTrue($enricher->enrichJob($unknownCategoryJob));

        $matchedJob->refresh();
        $unknownCategoryJob->refresh();

        // Exact taxonomy match must keep JobTitle's canonical category over Gemini's suggestion.
        $this->assertSame($softwareTitle->id, $matchedJob->job_title_id);
        $this->assertSame('software', $matchedJob->category);

        // Invalid category value from Gemini must be rejected, leaving matcher fallback ('general').
        $this->assertSame('general', $unknownCategoryJob->category);
    }

    public function test_aggregator_defers_notifications_for_gemini_eligible_jobs_and_notifies_after_enrichment(): void
    {
        Queue::fake();

        $alertsMock = Mockery::mock(SmartJobAlertService::class);
        $notifiedIds = [];
        $alertsMock->shouldReceive('resetBatch')->zeroOrMoreTimes();
        $alertsMock->shouldReceive('notifyForJob')
            ->andReturnUsing(function (JobNews $job) use (&$notifiedIds): array {
                $notifiedIds[] = $job->id;

                return ['sent' => 1, 'skipped' => 0];
            });
        $this->app->instance(SmartJobAlertService::class, $alertsMock);

        $aggregator = app(SaudiJobAggregatorService::class);
        $persist = new ReflectionMethod($aggregator, 'persistAggregatedJob');
        $persist->setAccessible(true);

        $base = [
            'language' => 'ar',
            'company' => 'شركة مثال',
            'location' => 'الرياض',
            'body' => 'تفاصيل الوظيفة الكاملة في الرياض.',
            'url' => 'https://example.com/job/10',
            'apply_url' => 'https://example.com/job/10',
            'apply_email' => null,
            'published_at' => now(),
            'valid_from' => now()->toDateString(),
            'valid_until' => now()->addDays(14)->toDateString(),
            'is_published' => true,
            'source' => 'direct',
            'job_title_id' => null,
            'category' => 'general',
            'city' => 'الرياض',
            'is_remote' => false,
        ];

        // 1) Structured Greenhouse job -> notified immediately, no Gemini job queued.
        $persist->invoke($aggregator, array_merge($base, [
            'title' => 'Senior Backend Engineer',
            'external_source' => 'greenhouse',
            'external_id' => 'gh-notify-1',
        ]));
        $ghJob = JobNews::where('external_id', 'gh-notify-1')->firstOrFail();
        $this->assertSame([$ghJob->id], $notifiedIds);
        Queue::assertNotPushed(EnrichJobNewsWithGeminiJob::class);

        // 2) Telegram job with Gemini configured -> notification deferred to enrichment job.
        $persist->invoke($aggregator, array_merge($base, [
            'title' => 'مهندس مدني - الرياض',
            'url' => 'https://example.com/job/11',
            'apply_url' => 'https://example.com/job/11',
            'external_source' => 'telegram_saudi',
            'external_id' => 'tg-notify-1',
        ]));
        $tgJob = JobNews::where('external_id', 'tg-notify-1')->firstOrFail();
        $this->assertSame([$ghJob->id], $notifiedIds);
        Queue::assertPushed(EnrichJobNewsWithGeminiJob::class, fn ($queued) => $queued->jobNewsId === $tgJob->id);

        // 3) Telegram job when Gemini returns is_job: true -> job notifies after enrichment.
        Http::fakeSequence()
            ->push([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode([
                        'is_job' => true,
                        'title' => 'مهندس مدني مشاريع',
                        'description' => 'مطلوب مهندس مدني مشاريع للعمل في الرياض بخبرة 3 سنوات في الإشراف الميداني.',
                        'company' => 'شركة البناء',
                        'city' => 'الرياض',
                        'category' => 'engineering',
                    ], JSON_UNESCAPED_UNICODE)]]],
                ]],
            ], 200)
            ->push([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode([
                        'is_job' => false,
                        'title' => 'دورة تدريبية',
                        'description' => 'ورشة عمل تدريبية مجانية للخريجين.',
                        'category' => 'general',
                    ], JSON_UNESCAPED_UNICODE)]]],
                ]],
            ], 200);

        (new EnrichJobNewsWithGeminiJob($tgJob->id))->handle(
            app(GeminiJobEnricherService::class),
            $alertsMock,
        );
        $tgJob->refresh();
        $this->assertSame('engineering', $tgJob->category);
        $this->assertSame([$ghJob->id, $tgJob->id], $notifiedIds);

        // 4) Non-job unpublished by Gemini (is_job: false) -> MUST NOT notify.
        $nonJob = JobNews::create([
            'language' => 'ar',
            'title' => 'فرصة تطوير مهني',
            'body' => 'انضم لورشة عمل مجانية هذا الأسبوع.',
            'is_published' => true,
            'source' => 'direct',
            'external_source' => 'telegram_saudi',
            'external_id' => 'tg-nonjob-1',
        ]);

        (new EnrichJobNewsWithGeminiJob($nonJob->id))->handle(
            app(GeminiJobEnricherService::class),
            $alertsMock,
        );
        $nonJob->refresh();
        $this->assertFalse($nonJob->is_published);
        $this->assertSame([$ghJob->id, $tgJob->id], $notifiedIds);
    }

    public function test_refetch_preserves_gemini_enriched_fields_and_does_not_republish_rejected_posts(): void
    {
        $aggregator = app(SaudiJobAggregatorService::class);
        $persist = new ReflectionMethod($aggregator, 'persistAggregatedJob');
        $persist->setAccessible(true);

        // 1) A post previously unpublished by Gemini (is_job=false) must stay rejected on refetch.
        JobNews::create([
            'language' => 'ar',
            'title' => 'إعلان دورة',
            'body' => 'ورشة عمل',
            'is_published' => false,
            'ai_enriched_at' => now()->subHour(),
            'source' => 'direct',
            'external_source' => 'telegram_saudi',
            'external_id' => 'tg-rejected-99',
        ]);

        $status = $persist->invoke($aggregator, [
            'language' => 'ar',
            'title' => 'إعلان دورة',
            'company' => null,
            'location' => 'الرياض',
            'body' => 'ورشة عمل',
            'url' => 'https://example.com/1',
            'apply_url' => 'https://example.com/1',
            'apply_email' => null,
            'published_at' => now(),
            'valid_from' => now()->toDateString(),
            'valid_until' => now()->addDays(14)->toDateString(),
            'is_published' => true,
            'source' => 'direct',
            'external_source' => 'telegram_saudi',
            'external_id' => 'tg-rejected-99',
            'job_title_id' => null,
            'category' => 'general',
            'city' => 'الرياض',
            'is_remote' => false,
        ]);

        $this->assertSame('rejected', $status);
        $this->assertFalse((bool) JobNews::where('external_id', 'tg-rejected-99')->value('is_published'));

        // 2) An enriched published job keeps its cleaned title, body, and category on refetch.
        JobNews::create([
            'language' => 'ar',
            'title' => 'مهندس مدني أول',
            'body' => 'وصف نظيف ومنسق للوظيفة الهندسية.',
            'company' => 'شركة البناء الحديثة',
            'location' => 'الرياض',
            'city' => 'الرياض',
            'category' => 'engineering',
            'is_published' => true,
            'ai_enriched_at' => now()->subHour(),
            'source' => 'direct',
            'external_source' => 'telegram_saudi',
            'external_id' => 'tg-enriched-100',
        ]);

        $persist->invoke($aggregator, [
            'language' => 'ar',
            'title' => 'عاجل | فرصة وظيفية',
            'company' => null,
            'location' => 'المملكة العربية السعودية',
            'body' => '🔥 عاجل نص خام فوضوي #وظائف',
            'url' => 'https://example.com/apply/100',
            'apply_url' => 'https://example.com/apply/100',
            'apply_email' => null,
            'published_at' => now(),
            'valid_from' => now()->toDateString(),
            'valid_until' => now()->addDays(14)->toDateString(),
            'is_published' => true,
            'source' => 'direct',
            'external_source' => 'telegram_saudi',
            'external_id' => 'tg-enriched-100',
            'job_title_id' => null,
            'category' => 'general',
            'city' => null,
            'is_remote' => false,
        ]);

        $refetched = JobNews::where('external_id', 'tg-enriched-100')->firstOrFail();
        $this->assertSame('مهندس مدني أول', $refetched->title);
        $this->assertSame('وصف نظيف ومنسق للوظيفة الهندسية.', $refetched->body);
        $this->assertSame('engineering', $refetched->category);
        $this->assertSame('https://example.com/apply/100', $refetched->apply_url);
    }

    public function test_daily_budget_cap_stops_gemini_calls_when_exhausted(): void
    {
        config(['gemini_jobs.daily_limit' => 1]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => json_encode([
                        'is_job' => true,
                        'title' => 'أخصائي مختبرات طبية',
                        'description' => 'مطلوب أخصائي مختبرات طبية في جدة بخبرة سنتين.',
                        'category' => 'healthcare',
                    ], JSON_UNESCAPED_UNICODE)]]],
                ]],
            ], 200),
        ]);

        $enricher = app(GeminiJobEnricherService::class);

        $first = $enricher->extract('مطلوب أخصائي مختبرات طبية في جدة');
        $second = $enricher->extract('مطلوب ممرض في الرياض');

        $this->assertNotNull($first);
        $this->assertNull($second);
        $this->assertFalse($enricher->hasDailyBudget());
        Http::assertSentCount(1);
    }

    public function test_hybrid_gate_catches_greenhouse_html_and_long_unstructured_walls_while_skipping_structured_markdown(): void
    {
        $enricher = app(GeminiJobEnricherService::class);

        $structuredSources = ['greenhouse', 'greenhouse_tamara', 'workable_qiddiya', 'remotive_remote'];

        foreach ($structuredSources as $source) {
            // Raw HTML tag -> enrich.
            $rawHtmlJob = new JobNews([
                'title' => 'Senior Software Engineer',
                'body' => '<p>Build resilient APIs for Saudi payments.</p>',
                'external_source' => $source,
            ]);
            $this->assertTrue($enricher->shouldEnrich($rawHtmlJob), "Raw HTML on {$source} must trigger enrichment");

            // Entity-encoded HTML tag -> enrich.
            $encodedHtmlJob = new JobNews([
                'title' => 'Senior Software Engineer',
                'body' => '&lt;p&gt;&lt;strong&gt;About the Role&lt;/strong&gt;&lt;/p&gt;',
                'external_source' => $source,
            ]);
            $this->assertTrue($enricher->shouldEnrich($encodedHtmlJob), "Encoded HTML on {$source} must trigger enrichment");

            // Long unstructured wall of text (>= 280 chars without headings or bullets) -> enrich.
            $longWall = str_repeat('We are hiring an experienced backend engineer to scale distributed services in Riyadh. ', 5);
            $this->assertGreaterThanOrEqual(280, mb_strlen($longWall));
            $wallJob = new JobNews([
                'title' => 'Senior Software Engineer',
                'body' => $longWall,
                'external_source' => $source,
            ]);
            $this->assertTrue($enricher->shouldEnrich($wallJob), "Long unstructured wall on {$source} must trigger enrichment");

            // Long ALREADY structured Markdown (headings or bullets) -> skip AI (zero cost).
            $structuredMarkdown = "## About the Role\n{$longWall}\n- 5+ years PHP & Laravel";
            $structuredJob = new JobNews([
                'title' => 'Senior Software Engineer',
                'body' => $structuredMarkdown,
                'external_source' => $source,
            ]);
            $this->assertFalse($enricher->shouldEnrich($structuredJob), "Already-structured Markdown on {$source} must skip AI");

            // Bullet-only long structured ATS body -> skip AI.
            $bulletMarkdown = "- Core responsibility: {$longWall}";
            $bulletJob = new JobNews([
                'title' => 'Senior Software Engineer',
                'body' => $bulletMarkdown,
                'external_source' => $source,
            ]);
            $this->assertFalse($enricher->shouldEnrich($bulletJob), "Bullet-structured ATS body on {$source} must skip AI");

            // Short clean ATS body (< 280 chars, no HTML) -> skip AI.
            $shortCleanJob = new JobNews([
                'title' => 'Senior Software Engineer',
                'body' => 'Build scalable APIs for our Riyadh engineering team.',
                'external_source' => $source,
            ]);
            $this->assertFalse($enricher->shouldEnrich($shortCleanJob), "Short clean ATS body on {$source} must skip AI");
        }
    }

    public function test_extract_uses_1100_max_output_tokens_and_requests_clean_markdown_without_html_or_urls(): void
    {
        $capturedPayload = null;

        Http::fake([
            'generativelanguage.googleapis.com/*' => function (Request $request) use (&$capturedPayload) {
                $capturedPayload = $request->data();

                return Http::response([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => json_encode([
                            'is_job' => true,
                            'title' => 'مهندس بيانات',
                            'description' => "## نبذة عن الوظيفة\n- تحليل البيانات وبناء التقارير\n**المقر:** الرياض",
                            'company' => 'شركة البيانات',
                            'city' => 'الرياض',
                            'category' => 'data',
                        ], JSON_UNESCAPED_UNICODE)]]],
                    ]],
                ], 200);
            },
        ]);

        $job = JobNews::create([
            'language' => 'ar',
            'title' => 'فرصة عمل',
            'body' => 'شركة البيانات تطلب مهندس بيانات في الرياض لتحليل البيانات وبناء التقارير https://example.com/apply',
            'is_published' => true,
            'source' => 'direct',
            'external_source' => 'telegram_data',
            'external_id' => 'tg-md-1',
        ]);

        $this->assertTrue(app(GeminiJobEnricherService::class)->enrichJob($job));
        $job->refresh();

        $this->assertSame(1100, $capturedPayload['generationConfig']['maxOutputTokens'] ?? null);
        $sysInstruction = (string) ($capturedPayload['systemInstruction']['parts'][0]['text'] ?? '');
        $this->assertStringContainsString('Markdown', $sysInstruction);
        $this->assertStringContainsString('## ', $sysInstruction);
        $this->assertStringContainsString('zero HTML tags', $sysInstruction);
        $this->assertStringContainsString("## نبذة عن الوظيفة\n- تحليل البيانات وبناء التقارير\n**المقر:** الرياض", $job->body);
    }
}
