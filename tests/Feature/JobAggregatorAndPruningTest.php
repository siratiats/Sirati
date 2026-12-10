<?php

namespace Tests\Feature;

use App\Models\JobNews;
use App\Models\User;
use App\Services\Jobs\ApplyLinkExtractor;
use App\Services\Jobs\SaudiJobAggregatorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class JobAggregatorAndPruningTest extends TestCase
{
    use RefreshDatabase;

    public function test_sanitize_body_strips_urls_handles_and_publisher_lines(): void
    {
        $extractor = app(ApplyLinkExtractor::class);

        $raw = implode("\n", [
            'تعلن شركة النور عن توفر وظيفة مهندس برمجيات في الرياض',
            'الخبرة: 3 سنوات في تطوير التطبيقات',
            'رابط التقديم:',
            'https://careers.alnoor.sa/jobs/123',
            'المصدر: قناة أي وظيفة @ewdifh',
            'تابعونا على تيليجرام https://t.me/ewdifh',
        ]);

        $clean = $extractor->sanitizeBodyForDisplay($raw);

        $this->assertStringContainsString('مهندس برمجيات في الرياض', $clean);
        $this->assertStringContainsString('الخبرة: 3 سنوات', $clean);
        $this->assertStringNotContainsString('https://', $clean);
        $this->assertStringNotContainsString('t.me', $clean);
        $this->assertStringNotContainsString('@ewdifh', $clean);
        $this->assertStringNotContainsString('المصدر', $clean);
        $this->assertStringNotContainsString('رابط التقديم', $clean);
    }

    public function test_telegram_feed_rejects_posts_without_direct_apply_and_strips_source_from_valid_posts(): void
    {
        $html = <<<'HTML'
<div class="tgme_widget_message_wrap">
  <div class="tgme_widget_message" data-post="ewdifh/9001">
    <div class="tgme_widget_message_text">
      تعلن شركة التقنية عن وظيفة محلل بيانات في الرياض<br/>
      الخبرة المطلوبة: سنتان في تحليل البيانات<br/>
      رابط التقديم:<br/>
      <a href="https://careers.techcompany.sa/apply/42">https://careers.techcompany.sa/apply/42</a><br/>
      المصدر: قناة أي وظيفة @ewdifh
    </div>
    <time datetime="2026-12-08T09:00:00+00:00"></time>
  </div>
</div>
<div class="tgme_widget_message_wrap">
  <div class="tgme_widget_message" data-post="ewdifh/9002">
    <div class="tgme_widget_message_text">
      تعلن شركة أخرى عن وظيفة مدير مبيعات في جدة<br/>
      تابعونا على قناتنا <a href="https://t.me/ewdifh">https://t.me/ewdifh</a>
    </div>
    <time datetime="2026-12-08T09:05:00+00:00"></time>
  </div>
</div>
HTML;

        Http::fake([
            'https://t.me/s/ewdifh' => Http::response($html, 200),
        ]);

        $service = app(SaudiJobAggregatorService::class);
        $result = $service->aggregateTelegramFeed([
            'source' => 'telegram_ewdifh',
            'name' => 'أي وظيفة',
            'channel' => 'ewdifh',
            'type' => 'telegram',
        ]);

        $this->assertSame(1, $result['created']);
        $this->assertSame(1, $result['rejected']['no_direct_apply'] ?? 0);

        $job = JobNews::where('external_id', '9001')->firstOrFail();
        $this->assertSame('https://careers.techcompany.sa/apply/42', $job->apply_url);
        $this->assertSame('https://careers.techcompany.sa/apply/42', $job->url);
        $this->assertSame('direct', $job->source);
        $this->assertStringNotContainsString('https://', $job->body);
        $this->assertStringNotContainsString('@ewdifh', $job->body);
        $this->assertStringNotContainsString('t.me', (string) $job->url);

        // Verify mobile API payload also hides source_url/source_name and strips URLs from body
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $response = $this->getJson("/api/mobile/job-news/{$job->id}");
        $response->assertOk()
            ->assertJsonPath('data.apply_method', 'url')
            ->assertJsonPath('data.apply_url', 'https://careers.techcompany.sa/apply/42')
            ->assertJsonPath('data.url', null)
            ->assertJsonPath('data.source_url', null)
            ->assertJsonPath('data.source_name', null);

        $this->assertStringNotContainsString('https://', (string) $response->json('data.body'));
    }

    public function test_workable_greenhouse_and_smartrecruiters_adapters_ingest_direct_saudi_jobs(): void
    {
        Http::fake([
            'https://apply.workable.com/api/v3/accounts/foodics/jobs' => Http::response([
                'results' => [
                    [
                        'title' => 'Senior Flutter Engineer',
                        'shortcode' => 'ABC123',
                        'department' => ['Engineering'],
                        'location' => ['country' => 'Saudi Arabia', 'city' => 'Riyadh'],
                        'remote' => false,
                        'published' => now()->toIso8601String(),
                    ],
                    [
                        'title' => 'Sales Manager Germany',
                        'shortcode' => 'DEU999',
                        'department' => ['Sales'],
                        'location' => ['country' => 'Germany', 'city' => 'Berlin'],
                        'remote' => false,
                        'published' => now()->toIso8601String(),
                    ],
                ],
            ], 200),
            'https://boards-api.greenhouse.io/v1/boards/tamara/jobs*' => Http::response([
                'jobs' => [
                    [
                        'id' => 7711,
                        'title' => 'Product Manager - Payments',
                        'absolute_url' => 'https://boards.greenhouse.io/tamara/jobs/7711',
                        'location' => ['name' => 'Remote - MENA'],
                        'content' => '<p>Lead payments growth. Apply at https://tamara.co/careers</p>',
                        'updated_at' => now()->toIso8601String(),
                    ],
                ],
            ], 200),
            'https://api.smartrecruiters.com/v1/companies/Almosafer/postings*' => Http::response([
                'content' => [
                    [
                        'id' => 'SR5500',
                        'name' => 'Travel Operations Specialist',
                        'location' => ['country' => 'sa', 'city' => 'Jeddah', 'remote' => false],
                        'department' => ['label' => 'Operations'],
                        'releasedDate' => now()->toIso8601String(),
                    ],
                ],
            ], 200),
        ]);

        $service = app(SaudiJobAggregatorService::class);

        $w = $service->aggregateWorkableApi([
            'source' => 'workable_foodics',
            'company' => 'فودكس (Foodics)',
            'slug' => 'foodics',
            'type' => 'workable_api',
        ]);
        $g = $service->aggregateGreenhouseApi([
            'source' => 'greenhouse_tamara',
            'company' => 'تمارا (Tamara)',
            'board' => 'tamara',
            'type' => 'greenhouse_api',
        ]);
        $s = $service->aggregateSmartRecruitersApi([
            'source' => 'smartrecruiters_almosafer',
            'company' => 'المسافر (Almosafer)',
            'company_id' => 'Almosafer',
            'type' => 'smartrecruiters_api',
        ]);

        $this->assertSame(1, $w['created']);
        $this->assertSame(1, $w['rejected']['non_saudi'] ?? 0);
        $this->assertSame(1, $g['created']);
        $this->assertSame(1, $s['created']);

        $tamaraJob = JobNews::where('external_source', 'greenhouse_tamara')->firstOrFail();
        $this->assertSame('https://boards.greenhouse.io/tamara/jobs/7711', $tamaraJob->apply_url);
        $this->assertSame('enterprise', $tamaraJob->source_type);
        $this->assertStringNotContainsString('https://', $tamaraJob->body);
        $this->assertSame('direct', $tamaraJob->source);
    }

    public function test_prune_expired_command_deletes_jobs_older_than_30_days_and_keeps_recent_ones(): void
    {
        $oldJob = JobNews::create([
            'language' => 'ar',
            'title' => 'وظيفة قديمة قبل 35 يوماً',
            'body' => 'وصف قديم',
            'published_at' => now()->subDays(35),
            'valid_from' => now()->subDays(35)->toDateString(),
            'valid_until' => now()->subDays(14)->toDateString(),
            'is_published' => true,
        ]);

        $recentJob = JobNews::create([
            'language' => 'ar',
            'title' => 'وظيفة حديثة قبل 5 أيام',
            'body' => 'وصف حديث',
            'published_at' => now()->subDays(5),
            'valid_from' => now()->subDays(5)->toDateString(),
            'valid_until' => now()->addDays(25)->toDateString(),
            'is_published' => true,
        ]);

        // Dry run keeps both
        $this->artisan('jobs:prune-expired', ['--days' => 30, '--dry-run' => true])
            ->assertExitCode(0);
        $this->assertDatabaseHas('job_news', ['id' => $oldJob->id]);
        $this->assertDatabaseHas('job_news', ['id' => $recentJob->id]);

        // Real run deletes only the > 30 day job
        $this->artisan('jobs:prune-expired', ['--days' => 30])
            ->assertExitCode(0);
        $this->assertDatabaseMissing('job_news', ['id' => $oldJob->id]);
        $this->assertDatabaseHas('job_news', ['id' => $recentJob->id]);
    }

    public function test_bug_hunt_invariants_for_malformed_dates_expired_reingest_body_preservation_and_optional_feeds(): void
    {
        // 1. Legitimate lines starting with "قناة توزيع" or "Source and qualify" are preserved.
        $extractor = app(ApplyLinkExtractor::class);
        $preserved = $extractor->sanitizeBodyForDisplay(implode("\n", [
            'قناة توزيع: التجزئة والجملة',
            'Source and qualify new enterprise clients',
            'المصدر: قناة أي وظيفة',
            'Source: Telegram Channel',
        ]));
        $this->assertStringContainsString('قناة توزيع: التجزئة والجملة', $preserved);
        $this->assertStringContainsString('Source and qualify new enterprise clients', $preserved);
        $this->assertStringNotContainsString('المصدر:', $preserved);
        $this->assertStringNotContainsString('Source: Telegram', $preserved);

        // 2. Malformed date does not crash Workable feed, and >30-day-old job is skipped (no prune/re-ingest loop).
        Http::fake([
            'https://apply.workable.com/api/v3/accounts/qiddiya/jobs' => Http::response([
                'results' => [
                    [
                        'title' => 'Project Manager',
                        'shortcode' => 'BADDATE1',
                        'location' => ['country' => 'Saudi Arabia', 'city' => 'Riyadh'],
                        'remote' => false,
                        'published' => 'not-a-valid-date-string',
                    ],
                    [
                        'title' => 'Old Open Requisition',
                        'shortcode' => 'OLD60D',
                        'location' => ['country' => 'Saudi Arabia', 'city' => 'Riyadh'],
                        'remote' => false,
                        'published' => now()->subDays(60)->toIso8601String(),
                    ],
                ],
            ], 200),
        ]);

        $service = app(SaudiJobAggregatorService::class);
        $res = $service->aggregateWorkableApi([
            'source' => 'workable_qiddiya',
            'company' => 'شركة القدية للاستثمار',
            'slug' => 'qiddiya',
            'type' => 'workable_api',
        ]);

        $this->assertSame(1, $res['created']);
        $this->assertSame(1, $res['rejected']['expired'] ?? 0);
        $this->assertDatabaseHas('job_news', ['external_id' => 'BADDATE1']);
        $this->assertDatabaseMissing('job_news', ['external_id' => 'OLD60D']);

        // 3. Unconfigured optional API feeds (Careerjet, Jooble) do not appear as degraded in health checks.
        config(['services.careerjet.affid' => '', 'services.jooble.api_key' => '']);
        $healthSources = array_column($service->getFeedsHealth(), 'source');
        $this->assertNotContains('careerjet_sa', $healthSources);
        $this->assertNotContains('jooble_sa', $healthSources);
    }

    public function test_greenhouse_double_encoded_long_html_converts_to_markdown_without_truncating_mid_tag(): void
    {
        $bullets = implode('', array_map(
            fn (int $i): string => "<li>Responsibility item {$i}: design and ship resilient distributed services for Saudi merchants.</li>",
            range(1, 55),
        ));
        $rawHtml = '<h2><strong>نبذة عن الوظيفة</strong></h2>'
            .'<p><strong>Location: </strong>Riyadh,&nbsp;Saudi Arabia</p>'
            ."<h3>Requirements</h3><ul>{$bullets}</ul>"
            .'<p>Apply at <a href="https://tamara.co/careers">https://tamara.co/careers</a></p>';
        $doubleEncoded = htmlspecialchars($rawHtml, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        Http::fake([
            'https://boards-api.greenhouse.io/v1/boards/tamara/jobs*' => Http::response([
                'jobs' => [
                    [
                        'id' => 8812,
                        'title' => 'Staff Backend Engineer',
                        'absolute_url' => 'https://boards.greenhouse.io/tamara/jobs/8812',
                        'location' => ['name' => 'Riyadh, Saudi Arabia'],
                        'content' => $doubleEncoded,
                        'updated_at' => now()->toIso8601String(),
                    ],
                ],
            ], 200),
        ]);

        $res = app(SaudiJobAggregatorService::class)->aggregateGreenhouseApi([
            'source' => 'greenhouse_tamara',
            'company' => 'تمارا (Tamara)',
            'board' => 'tamara',
            'type' => 'greenhouse_api',
        ]);

        $this->assertSame(1, $res['created']);

        $job = JobNews::where('external_id', '8812')->firstOrFail();
        $this->assertLessThanOrEqual(3000, mb_strlen($job->body));
        $this->assertDoesNotMatchRegularExpression('/<[a-z\/][^>]*>?/i', $job->body);
        $this->assertStringNotContainsString('&lt;', $job->body);
        $this->assertStringNotContainsString('https://', $job->body);
        $this->assertStringContainsString('## نبذة عن الوظيفة', $job->body);
        $this->assertStringContainsString('**Location:** Riyadh, Saudi Arabia', $job->body);
        $this->assertStringContainsString('## Requirements', $job->body);
        $this->assertStringContainsString('- Responsibility item 1:', $job->body);

        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $apiBody = (string) $this->getJson("/api/mobile/job-news/{$job->id}")
            ->assertOk()
            ->json('data.body');

        $this->assertDoesNotMatchRegularExpression('/<[a-z\/][^>]*>?/i', $apiBody);
        $this->assertStringContainsString('## نبذة عن الوظيفة', $apiBody);
    }

    public function test_cleanup_legacy_jobs_command_dry_run_filters_and_preserves_clean_direct_jobs(): void
    {
        $nonDirect = JobNews::create([
            'language' => 'ar',
            'title' => 'وظيفة قديمة غير مباشرة',
            'body' => "## الوصف\n- عمل مكتبي",
            'source' => 'rss',
            'apply_url' => 'https://careers.example.sa/jobs/1',
            'published_at' => now()->subDays(2),
            'is_published' => true,
        ]);

        $noApply = JobNews::create([
            'language' => 'ar',
            'title' => 'وظيفة بدون رابط تقديم',
            'body' => "## الوصف\n- عمل مكتبي",
            'source' => 'direct',
            'apply_url' => 'https://t.me/somechannel/55',
            'apply_email' => '   ',
            'published_at' => now()->subDays(2),
            'is_published' => true,
        ]);

        $expiredNoPubDate = JobNews::create([
            'language' => 'ar',
            'title' => 'وظيفة منتهية بدون تاريخ نشر',
            'body' => "## الوصف\n- عمل مكتبي",
            'source' => 'direct',
            'apply_url' => 'https://careers.example.sa/jobs/2',
            'published_at' => null,
            'is_published' => true,
        ]);
        $expiredNoPubDate->forceFill(['created_at' => now()->subDays(45)])->saveQuietly();

        $rawHtmlJob = JobNews::create([
            'language' => 'en',
            'title' => 'Legacy HTML Job',
            'body' => '<p><strong>About</strong></p><p>Build APIs.</p>',
            'source' => 'direct',
            'apply_url' => 'https://careers.example.sa/jobs/3',
            'published_at' => now()->subDays(3),
            'ai_enriched_at' => now()->subDays(2),
            'is_published' => true,
        ]);

        $unformattedPlainJob = JobNews::create([
            'language' => 'ar',
            'title' => 'وظيفة نص غير منسق',
            'body' => 'مطلوب موظف إداري للعمل بدوام كامل في مدينة الرياض بدون تنسيق أو عناوين',
            'source' => 'direct',
            'apply_url' => 'https://careers.example.sa/jobs/4',
            'published_at' => now()->subDays(3),
            'ai_enriched_at' => null,
            'is_published' => true,
        ]);

        $cleanMarkdownDirect = JobNews::create([
            'language' => 'ar',
            'title' => 'مهندس برمجيات أول',
            'body' => "## نبذة عن الوظيفة\n- تطوير الأنظمة الخلفية في الرياض",
            'source' => 'direct',
            'apply_url' => 'https://careers.example.sa/jobs/5',
            'published_at' => now()->subDays(1),
            'ai_enriched_at' => null,
            'is_published' => true,
        ]);

        $cleanEnrichedEmailDirect = JobNews::create([
            'language' => 'ar',
            'title' => 'محاسب مالي',
            'body' => 'وصف مختصر ومنقح بالذكاء الاصطناعي بدون وسوم HTML.',
            'source' => 'direct',
            'apply_url' => null,
            'apply_email' => 'jobs@example.sa',
            'published_at' => now()->subDays(1),
            'ai_enriched_at' => now()->subHours(5),
            'is_published' => true,
        ]);

        // 1. Dry run with --include-unformatted deletes nothing.
        $this->artisan('jobs:cleanup-legacy', ['--days' => 30, '--include-unformatted' => true, '--dry-run' => true])
            ->expectsOutputToContain('Dry run: 5 legacy job(s) would be deleted')
            ->assertExitCode(0);
        foreach ([$nonDirect, $noApply, $expiredNoPubDate, $rawHtmlJob, $unformattedPlainJob, $cleanMarkdownDirect, $cleanEnrichedEmailDirect] as $row) {
            $this->assertDatabaseHas('job_news', ['id' => $row->id]);
        }

        // 2. Default run (without --include-unformatted) removes only non-direct, missing/denied apply, and expired.
        $this->artisan('jobs:cleanup-legacy', ['--days' => 30])
            ->expectsOutputToContain('Deleted 3 legacy job(s)')
            ->assertExitCode(0);
        $this->assertDatabaseMissing('job_news', ['id' => $nonDirect->id]);
        $this->assertDatabaseMissing('job_news', ['id' => $noApply->id]);
        $this->assertDatabaseMissing('job_news', ['id' => $expiredNoPubDate->id]);
        $this->assertDatabaseHas('job_news', ['id' => $rawHtmlJob->id]);
        $this->assertDatabaseHas('job_news', ['id' => $unformattedPlainJob->id]);
        $this->assertDatabaseHas('job_news', ['id' => $cleanMarkdownDirect->id]);
        $this->assertDatabaseHas('job_news', ['id' => $cleanEnrichedEmailDirect->id]);

        // 3. Run with --include-unformatted removes raw HTML and unenriched plain text while preserving clean direct jobs.
        $this->artisan('jobs:cleanup-legacy', ['--days' => 30, '--include-unformatted' => true])
            ->expectsOutputToContain('Deleted 2 legacy job(s)')
            ->assertExitCode(0);
        $this->assertDatabaseMissing('job_news', ['id' => $rawHtmlJob->id]);
        $this->assertDatabaseMissing('job_news', ['id' => $unformattedPlainJob->id]);
        $this->assertDatabaseHas('job_news', ['id' => $cleanMarkdownDirect->id]);
        $this->assertDatabaseHas('job_news', ['id' => $cleanEnrichedEmailDirect->id]);

        // 4. Idempotent second run deletes 0.
        $this->artisan('jobs:cleanup-legacy', ['--days' => 30, '--include-unformatted' => true])
            ->expectsOutputToContain('Deleted 0 legacy job(s)')
            ->assertExitCode(0);
    }
}
