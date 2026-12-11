<?php

namespace Tests\Feature;

use App\Http\Controllers\PublicJobsController;
use App\Models\JobNews;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PublicJobsSeoAndDeepLinkTest extends TestCase
{
    use RefreshDatabase;

    private function createJob(array $overrides = []): JobNews
    {
        static $seq = 1;
        $seq++;

        return JobNews::create(array_merge([
            'language' => 'en',
            'title' => "Software Engineer {$seq}",
            'company' => 'Qiddiya Investment',
            'location' => 'Riyadh, Saudi Arabia',
            'city' => 'riyadh',
            'is_remote' => false,
            'body' => "## Role\nBuild reliable backend APIs.\n\n- PHP 8.3 & Laravel\n- **PostgreSQL** tuning",
            'category' => 'software',
            'apply_url' => "https://jobs.workable.com/qiddiya/j/role-{$seq}",
            'apply_email' => null,
            'published_at' => now()->subDay(),
            'valid_from' => today()->subDay(),
            'valid_until' => today()->addDays(14),
            'is_published' => true,
            'external_source' => 'workable_qiddiya',
            'external_id' => "wk-{$seq}",
            'is_verified' => true,
            'source_type' => 'ats',
            'employment_type' => 'full_time',
            'skills_required' => ['Laravel', 'PostgreSQL'],
        ], $overrides));
    }

    public function test_public_jobs_index_renders_active_jobs_and_hides_inactive_in_both_languages(): void
    {
        $active = $this->createJob(['title' => 'Visible Cloud Architect']);
        $unpublished = $this->createJob(['title' => 'Hidden Unpublished Role', 'is_published' => false]);
        $expired = $this->createJob(['title' => 'Hidden Expired Role', 'valid_until' => today()->subDay()]);
        $future = $this->createJob(['title' => 'Hidden Future Role', 'valid_from' => today()->addDay()]);

        foreach (['/jobs', '/en/jobs'] as $path) {
            $res = $this->get($path);
            $res->assertOk();
            $res->assertSee($active->title);
            $res->assertSee($active->publicPath(), false);
            $res->assertDontSee($unpublished->title);
            $res->assertDontSee($expired->title);
            $res->assertDontSee($future->title);
        }
    }

    public function test_numeric_job_url_permanently_redirects_to_canonical_slug_and_preserves_query(): void
    {
        $job = $this->createJob([
            'title' => 'Senior Platform Engineer',
            'company' => 'NEOM Digital',
        ]);

        $res = $this->get("/jobs/{$job->id}?ref=user_77&utm_source=whatsapp&action=match");
        $res->assertStatus(301);

        $location = (string) $res->headers->get('Location');
        $parts = parse_url($location);
        $this->assertSame($job->publicPath(), $parts['path'] ?? null);
        parse_str((string) ($parts['query'] ?? ''), $query);
        $this->assertSame([
            'action' => 'match',
            'ref' => 'user_77',
            'utm_source' => 'whatsapp',
        ], $query);
    }

    public function test_ats_verified_job_renders_indexable_jobposting_schema_safely_and_logs_view(): void
    {
        foreach (JobNews::ATS_SEO_PREFIXES as $index => $prefix) {
            $job = $this->createJob([
                'external_source' => $index % 2 === 0 ? $prefix : "{$prefix}_company",
                'title' => "Staff Engineer </script><script>alert(1)</script> {$prefix}",
                'company' => 'Red Sea Global',
                'is_remote' => true,
            ]);

            $res = $this->get($job->publicPath().'?ref=share42&utm_source=ios_share');
            $res->assertOk();
            $res->assertSee('<meta name="robots" content="index, follow">', false);
            $res->assertSee('<script type="application/ld+json">', false);
            $res->assertSee('"@type": "JobPosting"', false);
            $res->assertSee('"directApply": true', false);
            $res->assertSee('"addressCountry": "SA"', false);
            $res->assertSee('"jobLocationType": "TELECOMMUTE"', false);
            // Raw closing script tag must be hex-escaped inside JSON-LD.
            $res->assertDontSee('Engineer </script><script>', false);
            $res->assertSee(\sprintf('href="/go/jobs/%d/app?ref=share42"', $job->id), false);

            $this->assertDatabaseHas('job_share_clicks', [
                'job_news_id' => $job->id,
                'event' => 'view',
                'ref_code' => 'share42',
                'utm_source' => 'ios_share',
            ]);
        }
    }

    public function test_telegram_scraped_job_is_noindex_without_jsonld_and_masks_saudi_phone_numbers(): void
    {
        $job = $this->createJob([
            'language' => 'ar',
            'title' => 'محاسب مالي في جدة',
            'company' => 'شركة أفق',
            'location' => 'جدة',
            'city' => 'jeddah',
            'external_source' => 'telegram_jobs_sa',
            'is_verified' => false,
            'source_type' => 'telegram',
            'apply_url' => 'https://careers.example.sa/apply/19',
            'body' => "للتواصل واتساب 0551234567 أو الاتصال على +966 50 987 6543 مباشرة.",
        ]);

        $res = $this->get($job->publicPath());
        $res->assertOk();
        $res->assertSee('<meta name="robots" content="noindex, follow">', false);
        $res->assertDontSee('<script type="application/ld+json">', false);
        $res->assertDontSee('0551234567');
        $res->assertDontSee('50 987 6543');
        $res->assertSee('[التواصل عبر رابط التقديم المباشر]');
    }

    public function test_expired_unpublished_and_missing_jobs_return_410_gone_with_similar_active_jobs(): void
    {
        $similar = $this->createJob([
            'title' => 'Active Backend Developer',
            'city' => 'riyadh',
            'category' => 'software',
        ]);
        $expired = $this->createJob([
            'title' => 'Closed Backend Developer',
            'city' => 'riyadh',
            'category' => 'software',
            'valid_until' => today()->subDay(),
        ]);
        $unpublished = $this->createJob([
            'title' => 'Draft Backend Developer',
            'is_published' => false,
        ]);

        foreach ([$expired->publicPath(), "/jobs/{$unpublished->id}", '/jobs/999999'] as $path) {
            $res = $this->get($path);
            $res->assertStatus(410);
            $res->assertSee('<meta name="robots" content="noindex, follow">', false);
            $res->assertDontSee('application/ld+json', false);
            $res->assertSee($similar->title);
        }
    }

    public function test_city_and_category_hubs_enforce_minimum_index_threshold_and_404_unknown(): void
    {
        for ($i = 0; $i < PublicJobsController::MIN_HUB_INDEX_COUNT - 1; $i++) {
            $this->createJob([
                'city' => 'dammam',
                'category' => 'finance',
                'external_source' => 'greenhouse_corp',
            ]);
        }

        $this->get('/jobs/city/dammam')
            ->assertOk()
            ->assertSee('<meta name="robots" content="noindex, follow">', false);
        $this->get('/jobs/category/finance')
            ->assertOk()
            ->assertSee('<meta name="robots" content="noindex, follow">', false);

        $sitemapBelow = $this->get('/sitemap-jobs.xml')->assertOk()->getContent();
        $this->assertStringNotContainsString('/jobs/city/dammam', $sitemapBelow);
        $this->assertStringNotContainsString('/jobs/category/finance', $sitemapBelow);

        // Fifth active job promotes both hubs to indexable and includes them in sitemap.
        $this->createJob([
            'city' => 'dammam',
            'category' => 'finance',
            'external_source' => 'greenhouse_corp',
        ]);

        $this->get('/jobs/city/dammam')
            ->assertOk()
            ->assertSee('<meta name="robots" content="index, follow">', false);
        $this->get('/jobs/category/finance')
            ->assertOk()
            ->assertSee('<meta name="robots" content="index, follow">', false);

        $sitemapAbove = $this->get('/sitemap-jobs.xml')->assertOk()->getContent();
        $this->assertStringContainsString('/jobs/city/dammam', $sitemapAbove);
        $this->assertStringContainsString('/jobs/category/finance', $sitemapAbove);

        $this->get('/jobs/city/atlantis')->assertStatus(404);
        $this->get('/jobs/category/unknown_sector')->assertStatus(404);
    }

    public function test_sitemap_jobs_xml_contains_only_active_ats_verified_jobs(): void
    {
        $atsJob = $this->createJob([
            'title' => 'Principal SRE',
            'external_source' => 'ashby_hq',
        ]);
        $telegramJob = $this->createJob([
            'title' => 'Telegram Unverified Role',
            'external_source' => 'telegram_saudi',
            'is_verified' => false,
        ]);
        $expiredAtsJob = $this->createJob([
            'title' => 'Expired ATS Role',
            'external_source' => 'lever_io',
            'valid_until' => today()->subDays(2),
        ]);
        $unpublishedAtsJob = $this->createJob([
            'title' => 'Unpublished ATS Role',
            'external_source' => 'workable_demo',
            'is_published' => false,
        ]);

        $res = $this->get('/sitemap-jobs.xml');
        $res->assertOk();
        $this->assertStringContainsString('application/xml', (string) $res->headers->get('Content-Type'));
        $xml = $res->getContent();
        $this->assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', trim($xml));
        $this->assertStringContainsString($atsJob->publicUrl(), $xml);
        $this->assertStringNotContainsString($telegramJob->publicUrl(), $xml);
        $this->assertStringNotContainsString($expiredAtsJob->publicUrl(), $xml);
        $this->assertStringNotContainsString($unpublishedAtsJob->publicUrl(), $xml);
    }

    public function test_well_known_app_link_manifests_return_expected_json(): void
    {
        config([
            'services.mobile_links.ios_team_id' => 'ABCDE12345',
            'services.mobile_links.ios_bundle_id' => 'com.sirati.sirati',
            'services.mobile_links.android_package' => 'com.sirati.sirati',
            'services.mobile_links.android_sha256_fingerprints' => ['11:22:33:44'],
        ]);

        $aasa = $this->get('/.well-known/apple-app-site-association');
        $aasa->assertOk();
        $aasaData = $aasa->json();
        $this->assertSame(['ABCDE12345.com.sirati.sirati'], $aasaData['applinks']['details'][0]['appIDs']);
        $components = $aasaData['applinks']['details'][0]['components'];
        $this->assertContains(['/' => '/jobs/city/*', 'exclude' => true, 'comment' => 'Keep SEO city hub pages in browser'], $components);
        $this->assertContains(['/' => '/jobs/category/*', 'exclude' => true, 'comment' => 'Keep SEO category hub pages in browser'], $components);

        $assetLinks = $this->get('/.well-known/assetlinks.json');
        $assetLinks->assertOk();
        $this->assertSame('com.sirati.sirati', $assetLinks->json('0.target.package_name'));
        $this->assertSame(['11:22:33:44'], $assetLinks->json('0.target.sha256_cert_fingerprints'));
    }

    public function test_go_jobs_redirects_log_clicks_and_preserve_utm_and_referrer(): void
    {
        $job = $this->createJob([
            'apply_url' => 'https://jobs.lever.co/acme/backend-engineer',
        ]);
        $inactive = $this->createJob(['is_published' => false]);

        $applyRes = $this->get("/go/jobs/{$job->id}/apply?ref=friend9");
        $applyRes->assertRedirect("https://jobs.lever.co/acme/backend-engineer?utm_source=siratie&utm_medium=job_share&utm_campaign=job_{$job->id}");
        $this->assertDatabaseHas('job_share_clicks', [
            'job_news_id' => $job->id,
            'event' => 'apply',
            'ref_code' => 'friend9',
        ]);

        $androidAppRes = $this->withHeaders([
            'User-Agent' => 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36',
        ])->get("/go/jobs/{$job->id}/app?ref=friend9");
        $androidAppRes->assertRedirect(
            'https://play.google.com/store/apps/details?id=com.sirati.sirati&referrer='.rawurlencode("job_{$job->id}&ref_friend9")
        );
        $this->assertDatabaseHas('job_share_clicks', [
            'job_news_id' => $job->id,
            'event' => 'open_app',
            'platform' => 'android',
        ]);

        $iosTailorRes = $this->withHeaders([
            'User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X)',
        ])->get("/go/jobs/{$job->id}/tailor?ref=friend9");
        $iosTailorRes->assertRedirect(config('services.mobile_links.ios_app_store_url'));
        $this->assertDatabaseHas('job_share_clicks', [
            'job_news_id' => $job->id,
            'event' => 'tailor_cv',
            'platform' => 'ios',
        ]);

        $this->get("/go/jobs/{$inactive->id}/apply")->assertRedirect('/jobs');
        $this->assertSame(3, DB::table('job_share_clicks')->where('job_news_id', $job->id)->count());
    }

    public function test_dead_link_checker_unpublishes_only_404_and_410_and_honors_dry_run(): void
    {
        $live = $this->createJob(['apply_url' => 'https://careers.example.sa/jobs/ok-200']);
        $blocked = $this->createJob(['apply_url' => 'https://careers.example.sa/jobs/waf-403']);
        $rateLimited = $this->createJob(['apply_url' => 'https://careers.example.sa/jobs/rate-429']);
        $serverErr = $this->createJob(['apply_url' => 'https://careers.example.sa/jobs/err-500']);
        $notFound = $this->createJob(['apply_url' => 'https://careers.example.sa/jobs/dead-404']);
        $gone = $this->createJob(['apply_url' => 'https://careers.example.sa/jobs/dead-410']);

        Http::fake([
            'https://careers.example.sa/jobs/ok-200' => Http::response('', 200),
            'https://careers.example.sa/jobs/waf-403' => Http::response('', 403),
            'https://careers.example.sa/jobs/rate-429' => Http::response('', 429),
            'https://careers.example.sa/jobs/err-500' => Http::response('', 500),
            'https://careers.example.sa/jobs/dead-404' => Http::response('', 404),
            'https://careers.example.sa/jobs/dead-410' => Http::response('', 410),
        ]);

        $this->artisan('jobs:check-dead-links', ['--dry-run' => true])->assertSuccessful();
        $this->assertTrue($notFound->fresh()->is_published);
        $this->assertTrue($gone->fresh()->is_published);

        $this->artisan('jobs:check-dead-links', ['--limit' => 20])->assertSuccessful();
        $this->assertTrue($live->fresh()->is_published);
        $this->assertTrue($blocked->fresh()->is_published);
        $this->assertTrue($rateLimited->fresh()->is_published);
        $this->assertTrue($serverErr->fresh()->is_published);
        $this->assertFalse($notFound->fresh()->is_published);
        $this->assertFalse($gone->fresh()->is_published);
    }

    public function test_dead_link_checker_rotates_through_all_active_jobs_via_link_checked_at(): void
    {
        $jobs = [];
        for ($i = 0; $i < 4; $i++) {
            $jobs[] = $this->createJob([
                'apply_url' => "https://careers.example.sa/jobs/rotate-{$i}",
            ]);
        }

        Http::fake([
            'https://careers.example.sa/jobs/rotate-*' => Http::response('', 200),
        ]);

        // Dry run must leave all link_checked_at timestamps untouched.
        $this->artisan('jobs:check-dead-links', ['--limit' => 2, '--dry-run' => true])->assertSuccessful();
        foreach ($jobs as $job) {
            $this->assertNull($job->fresh()->link_checked_at);
        }

        // First live run checks 2 jobs; remaining 2 stay unchecked.
        $this->artisan('jobs:check-dead-links', ['--limit' => 2])->assertSuccessful();
        $this->assertNotNull($jobs[0]->fresh()->link_checked_at);
        $this->assertNotNull($jobs[1]->fresh()->link_checked_at);
        $this->assertNull($jobs[2]->fresh()->link_checked_at);
        $this->assertNull($jobs[3]->fresh()->link_checked_at);

        // Second live run advances to the remaining 2 unchecked jobs.
        $this->artisan('jobs:check-dead-links', ['--limit' => 2])->assertSuccessful();
        foreach ($jobs as $job) {
            $this->assertNotNull($job->fresh()->link_checked_at);
        }
    }

    public function test_sitemap_filters_ats_jobs_before_applying_max_limit(): void
    {
        $olderAts = $this->createJob([
            'title' => 'Principal Security Architect',
            'external_source' => 'workable_security',
            'published_at' => now()->subDays(5),
        ]);

        $now = now()->toDateTimeString();
        $newerPublishedAt = now()->subHour()->toDateTimeString();
        $rows = [];
        $totalNewerTelegram = PublicJobsController::MAX_SITEMAP_JOBS + 10;
        for ($i = 1; $i <= $totalNewerTelegram; $i++) {
            $rows[] = [
                'language' => 'ar',
                'title' => "وظيفة تيليجرام رقم {$i}",
                'body' => 'تفاصيل الوظيفة',
                'category' => 'general',
                'apply_url' => "https://careers.example.sa/jobs/tg-{$i}",
                'published_at' => $newerPublishedAt,
                'is_published' => true,
                'external_source' => 'telegram_feed',
                'external_id' => "tg-bulk-{$i}",
                'is_verified' => false,
                'source_type' => 'telegram',
                'employment_type' => 'full_time',
                'created_at' => $now,
                'updated_at' => $now,
            ];
            if (\count($rows) === 250) {
                DB::table('job_news')->insert($rows);
                $rows = [];
            }
        }
        if ($rows !== []) {
            DB::table('job_news')->insert($rows);
        }

        $xml = $this->get('/sitemap-jobs.xml')->assertOk()->getContent();
        $this->assertStringContainsString($olderAts->publicUrl(), $xml);
    }

    public function test_append_utm_preserves_fragments_and_deduplicates_utm_parameters(): void
    {
        $hashPortal = $this->createJob([
            'apply_url' => 'https://careers.acme.sa/portal#/jobs/42',
        ]);
        $queryWithHash = $this->createJob([
            'apply_url' => 'https://careers.acme.sa/apply?ref=ext&utm_source=old_src#top',
        ]);

        $this->get("/go/jobs/{$hashPortal->id}/apply")->assertRedirect(
            "https://careers.acme.sa/portal?utm_source=siratie&utm_medium=job_share&utm_campaign=job_{$hashPortal->id}#/jobs/42"
        );

        $loc = (string) $this->get("/go/jobs/{$queryWithHash->id}/apply")->assertStatus(302)->headers->get('Location');
        $parts = parse_url($loc);
        $this->assertSame('top', $parts['fragment'] ?? null);
        parse_str((string) ($parts['query'] ?? ''), $query);
        $this->assertSame([
            'ref' => 'ext',
            'utm_source' => 'siratie',
            'utm_medium' => 'job_share',
            'utm_campaign' => "job_{$queryWithHash->id}",
        ], $query);
    }

    public function test_paginated_and_filtered_job_listings_render_noindex(): void
    {
        for ($i = 0; $i < 22; $i++) {
            $this->createJob([
                'city' => 'khobar',
                'category' => 'data',
                'external_source' => 'greenhouse_data',
            ]);
        }

        $this->get('/jobs')
            ->assertOk()
            ->assertSee('<meta name="robots" content="index, follow">', false);
        $this->get('/jobs?page=2')
            ->assertOk()
            ->assertSee('<meta name="robots" content="noindex, follow">', false);
        $this->get('/jobs?city=khobar')
            ->assertOk()
            ->assertSee('<meta name="robots" content="noindex, follow">', false);
        $this->get('/jobs?q=Engineer')
            ->assertOk()
            ->assertSee('<meta name="robots" content="noindex, follow">', false);

        $this->get('/jobs/city/khobar')
            ->assertOk()
            ->assertSee('<meta name="robots" content="index, follow">', false);
        $this->get('/jobs/city/khobar?page=2')
            ->assertOk()
            ->assertSee('<meta name="robots" content="noindex, follow">', false);
    }

    public function test_invalid_utf8_in_job_body_still_emits_valid_json_ld(): void
    {
        $job = $this->createJob([
            'title' => 'Data Engineer',
            'external_source' => 'lever_data',
            'body' => "Summary \xC3\x28 invalid sequence",
        ]);

        $res = $this->get($job->publicPath());
        $res->assertOk();
        $res->assertSee('<script type="application/ld+json">', false);
        $res->assertSee('"@type": "JobPosting"', false);
        $res->assertDontSee("<script type=\"application/ld+json\"></script>", false);
    }

    public function test_mobile_job_news_api_exposes_canonical_share_url(): void
    {
        $job = $this->createJob([
            'title' => 'Café Manager',
            'company' => 'AlUla Hospitality',
        ]);

        $res = $this->getJson('/api/mobile/job-news');
        $res->assertOk();
        $item = collect($res->json('data.items'))->firstWhere('id', $job->id);
        $this->assertIsArray($item);
        $this->assertSame($job->publicUrl(), $item['share_url'] ?? null);
        $this->assertStringContainsString('-cafe-manager-alula-hospitality', (string) ($item['share_url'] ?? ''));

        $detail = $this->getJson("/api/mobile/job-news/{$job->id}");
        $detail->assertOk();
        $this->assertSame($job->publicUrl(), $detail->json('data.share_url'));
    }
}
