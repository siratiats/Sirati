<?php

namespace Tests\Feature;

use App\Models\City;
use App\Models\CvTemplate;
use App\Models\EducationContent;
use App\Models\JobNews;
use App\Models\JobTitle;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PerfContentCacheTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    public function test_dashboard_latest_news_caches_null_and_row_and_invalidates_on_save_and_delete(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        // First empty call populates cache with sentinel array so null is cached.
        $firstEmpty = $this->getJson('/api/mobile/dashboard?lang=ar')->assertOk()->json('data.latest_news');
        $this->assertNull($firstEmpty);
        $this->assertTrue(Cache::has(JobNews::latestNewsCacheKey('ar')));

        $queries = $this->countQueriesMatching(
            fn () => $this->assertNull($this->getJson('/api/mobile/dashboard?lang=ar')->assertOk()->json('data.latest_news')),
            'job_news'
        );
        $this->assertSame(0, $queries, 'Expected cached null latest_news to issue 0 job_news queries.');

        // Creating a JobNews row invalidates immediately.
        $publishedAt = Carbon::parse('2026-11-01 09:00:00');
        $job = JobNews::create([
            'language' => 'ar',
            'title' => 'مهندس برمجيات',
            'location' => 'الرياض',
            'body' => 'وصف الوظيفة',
            'is_published' => true,
            'published_at' => $publishedAt,
        ]);

        $this->assertFalse(Cache::has(JobNews::latestNewsCacheKey('ar')));
        $this->assertFalse(Cache::has(JobNews::latestNewsCacheKey('en')));

        $first = $this->getJson('/api/mobile/dashboard?lang=ar')->assertOk()->json('data.latest_news');
        $this->assertSame([
            'id' => $job->id,
            'title' => 'مهندس برمجيات',
            'location' => 'الرياض',
            'published_at' => $publishedAt->toISOString(),
        ], $first);

        // Second call returns identical payload with 0 job_news queries.
        $second = null;
        $queries = $this->countQueriesMatching(
            function () use (&$second): void {
                $second = $this->getJson('/api/mobile/dashboard?lang=ar')->assertOk()->json('data.latest_news');
            },
            'job_news'
        );
        $this->assertSame(0, $queries);
        $this->assertSame($first, $second);

        // English stays null (language isolated).
        $this->assertNull($this->getJson('/api/mobile/dashboard?lang=en')->assertOk()->json('data.latest_news'));

        // Same-second update invalidates immediately.
        $job->update(['title' => 'مطور واجهات']);
        $updated = $this->getJson('/api/mobile/dashboard?lang=ar')->assertOk()->json('data.latest_news');
        $this->assertSame('مطور واجهات', $updated['title']);

        // Reassigning language invalidates both ar and en.
        $job->update(['language' => 'en']);
        $this->assertNull($this->getJson('/api/mobile/dashboard?lang=ar')->assertOk()->json('data.latest_news'));
        $this->assertSame($job->id, $this->getJson('/api/mobile/dashboard?lang=en')->assertOk()->json('data.latest_news.id'));

        // Deleting invalidates immediately.
        $job->delete();
        $this->assertNull($this->getJson('/api/mobile/dashboard?lang=en')->assertOk()->json('data.latest_news'));
    }

    public function test_cv_templates_caches_supports_etag_304_and_invalidates_on_write_delete_restore(): void
    {
        $template = CvTemplate::create([
            'name_ar' => 'كلاسيكي',
            'name_en' => 'Classic',
            'slug' => 'classic',
            'renderer_key' => 'classic_rtl',
            'language_direction' => 'rtl',
            'supported_languages' => ['ar', 'en'],
            'supported_sections' => ['summary'],
            'is_active' => true,
            'is_default' => true,
            'is_premium' => false,
            'sort_order' => 1,
        ]);

        CvTemplate::create([
            'name_ar' => 'عربي فقط',
            'name_en' => 'Arabic Only',
            'slug' => 'ar-only',
            'renderer_key' => 'classic_rtl',
            'language_direction' => 'rtl',
            'supported_languages' => ['ar'],
            'is_active' => true,
            'sort_order' => 2,
        ]);

        $resAr = $this->getJson('/api/mobile/cv-templates?lang=ar')->assertOk();
        $etagAr = $resAr->headers->get('ETag');
        $this->assertNotEmpty($etagAr);
        $this->assertStringContainsString('max-age=300', (string) $resAr->headers->get('Cache-Control'));
        $this->assertStringContainsString('Accept-Language', (string) $resAr->headers->get('Vary'));
        $this->assertSame(['classic', 'ar-only'], collect($resAr->json('data.items'))->pluck('slug')->all());
        $this->assertSame('كلاسيكي', $resAr->json('data.items.0.name'));

        // Second request uses cache (0 cv_templates queries) and returns matching ETag.
        $queries = $this->countQueriesMatching(function () use ($etagAr): void {
            $res = $this->getJson('/api/mobile/cv-templates?lang=ar')->assertOk();
            $this->assertSame($etagAr, $res->headers->get('ETag'));
        }, 'cv_templates');
        $this->assertSame(0, $queries);

        // If-None-Match returns 304 (exact, weak, and comma-separated).
        $this->getJson('/api/mobile/cv-templates?lang=ar', ['If-None-Match' => $etagAr])
            ->assertStatus(304)
            ->assertHeader('ETag', $etagAr);
        $this->getJson('/api/mobile/cv-templates?lang=ar', ['If-None-Match' => '"other", W/'.$etagAr])
            ->assertStatus(304);

        // Different language filters differently and produces a different ETag (0 DB queries).
        $resEn = null;
        $enQueries = $this->countQueriesMatching(function () use (&$resEn): void {
            $resEn = $this->getJson('/api/mobile/cv-templates?lang=en')->assertOk();
        }, 'cv_templates');
        $this->assertSame(0, $enQueries);
        $this->assertSame(['classic'], collect($resEn->json('data.items'))->pluck('slug')->all());
        $this->assertSame('Classic', $resEn->json('data.items.0.name'));
        $this->assertNotSame($etagAr, $resEn->headers->get('ETag'));

        // Updating invalidates cache and changes ETag.
        $template->update(['name_ar' => 'كلاسيكي محدث']);
        $this->assertFalse(Cache::has(CvTemplate::ACTIVE_CACHE_KEY));
        $afterUpdate = $this->getJson('/api/mobile/cv-templates?lang=ar')->assertOk();
        $this->assertSame('كلاسيكي محدث', $afterUpdate->json('data.items.0.name'));
        $this->assertNotSame($etagAr, $afterUpdate->headers->get('ETag'));

        // Soft deleting and restoring both invalidate cache immediately.
        $template->delete();
        $this->assertSame(['ar-only'], collect($this->getJson('/api/mobile/cv-templates?lang=ar')->assertOk()->json('data.items'))->pluck('slug')->all());

        $template->restore();
        $this->assertSame(['classic', 'ar-only'], collect($this->getJson('/api/mobile/cv-templates?lang=ar')->assertOk()->json('data.items'))->pluck('slug')->all());
    }

    public function test_education_caches_per_language_keeps_user_role_uncached_and_invalidates(): void
    {
        $row = EducationContent::create([
            'language' => 'en',
            'type' => 'study',
            'title' => 'Intro to SQL',
            'body' => 'Learn SELECT and JOIN.',
            'duration_label' => '2h',
            'sort_order' => 1,
            'is_featured' => false,
            'is_published' => true,
        ]);

        EducationContent::create([
            'language' => 'en',
            'type' => 'study',
            'title' => 'Featured Track',
            'body' => 'Deep dive.',
            'badge' => 'Editor pick',
            'sort_order' => 0,
            'is_featured' => true,
            'is_published' => true,
        ]);

        $first = $this->getJson('/api/mobile/education?lang=en&type=study')->assertOk()->json('data');
        $this->assertTrue(Cache::has(EducationContent::cacheKey('en')));
        $this->assertCount(1, $first['study_cards']);
        $this->assertSame('Featured Track', $first['featured_course']['title']);

        $queries = $this->countQueriesMatching(function () use ($first): void {
            $second = $this->getJson('/api/mobile/education?lang=en&type=study')->assertOk()->json('data');
            $this->assertSame($first, $second);
        }, 'education_contents');
        $this->assertSame(0, $queries);

        // User-specific target_role is never cached across users.
        $titleA = JobTitle::create([
            'slug' => 'nurse-'.Str::random(4),
            'name_en' => 'Nurse',
            'name_ar' => 'ممرض',
            'category' => 'health',
            'is_active' => true,
        ]);
        $titleB = JobTitle::create([
            'slug' => 'analyst-'.Str::random(4),
            'name_en' => 'Analyst',
            'name_ar' => 'محلل',
            'category' => 'finance',
            'is_active' => true,
        ]);

        Sanctum::actingAs(User::factory()->create(['job_title_id' => $titleA->id]));
        $this->assertSame('Nurse', $this->getJson('/api/mobile/education?lang=en&type=study')->assertOk()->json('data.target_role'));

        Sanctum::actingAs(User::factory()->create(['job_title_id' => $titleB->id]));
        $this->assertSame('Analyst', $this->getJson('/api/mobile/education?lang=en&type=study')->assertOk()->json('data.target_role'));

        // Updating and changing language invalidate both languages.
        $row->update(['title' => 'SQL Fundamentals', 'language' => 'ar']);
        $this->assertFalse(Cache::has(EducationContent::cacheKey('en')));
        $this->assertFalse(Cache::has(EducationContent::cacheKey('ar')));
        $this->assertSame([], $this->getJson('/api/mobile/education?lang=en&type=study')->assertOk()->json('data.study_cards'));
        $this->assertSame('SQL Fundamentals', $this->getJson('/api/mobile/education?lang=ar&type=study')->assertOk()->json('data.study_cards.0.title'));

        // Deleting invalidates immediately.
        $row->delete();
        $this->assertSame([], $this->getJson('/api/mobile/education?lang=ar&type=study')->assertOk()->json('data.study_cards'));
    }

    public function test_job_news_sanitized_body_is_cached_and_invalidated_on_edit_and_delete(): void
    {
        $job = JobNews::create([
            'language' => 'ar',
            'title' => 'مهندس Laravel',
            'company' => 'شركة تقنية',
            'location' => 'الرياض',
            'body' => "مطلوب مطور Laravel\nللتقديم عبر الواتساب: 0500000000\nتابعونا https://t.me/example_channel",
            'is_published' => true,
            'published_at' => now(),
        ]);

        $cacheKey = JobNews::sanitizedBodyCacheKey((int) $job->id, $job->updated_at->getTimestamp());

        $first = $this->getJson('/api/mobile/job-news?lang=ar&category=tech')->assertOk()->json('data.items.0');
        $this->assertSame('tech', $first['category']);
        $this->assertStringNotContainsString('t.me', $first['body']);
        $this->assertNotNull($first['apply_instructions']);
        $this->assertTrue(Cache::has($cacheKey));
        $this->assertSame($first['body'], Cache::get($cacheKey)['body']);
        $this->assertSame($first['apply_instructions'], Cache::get($cacheKey)['apply_instructions']);

        // Updating body immediately invalidates cached sanitized payload (even within the same second).
        $job->update(['body' => 'وصف محدث بدون تعليمات خاصة']);
        $afterEdit = $this->getJson("/api/mobile/job-news/{$job->id}?lang=ar")->assertOk()->json('data');
        $this->assertSame('وصف محدث بدون تعليمات خاصة', $afterEdit['body']);
        $this->assertNull($afterEdit['apply_instructions']);

        // Deleting removes sanitized cache entry.
        $newKey = JobNews::sanitizedBodyCacheKey((int) $job->id, $job->updated_at->getTimestamp());
        $this->assertTrue(Cache::has($newKey));
        $job->delete();
        $this->assertFalse(Cache::has($newKey));
    }

    public function test_job_news_region_memoizes_cities_table_check_in_production(): void
    {
        City::create([
            'code' => 'riyadh',
            'slug' => 'riyadh',
            'name_ar' => 'الرياض',
            'name_en' => 'Riyadh',
            'region' => 'central',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        JobNews::create([
            'language' => 'ar',
            'title' => 'محلل أعمال',
            'location' => 'الرياض',
            'city' => 'riyadh',
            'body' => 'تفاصيل الوظيفة',
            'is_published' => true,
            'published_at' => now(),
        ]);

        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            $first = $this->getJson('/api/mobile/job-news?lang=ar&region=central')->assertOk()->json('data.items');
            $this->assertCount(1, $first);

            $schemaQueries = $this->countQueriesMatching(function () use ($first): void {
                $second = $this->getJson('/api/mobile/job-news?lang=ar&region=central')->assertOk()->json('data.items');
                $this->assertSame(array_column($first, 'id'), array_column($second, 'id'));
            }, 'sqlite_master');
            $this->assertSame(0, $schemaQueries, 'Expected cities table existence check to be memoized in production.');
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }

    public function test_job_titles_and_cities_return_etag_304_and_cache_control_86400(): void
    {
        JobTitle::create([
            'slug' => 'software-engineer',
            'name_ar' => 'مهندس برمجيات',
            'name_en' => 'Software Engineer',
            'category' => 'tech',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        City::create([
            'code' => 'jeddah',
            'slug' => 'jeddah',
            'name_ar' => 'جدة',
            'name_en' => 'Jeddah',
            'region' => 'western',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        foreach ([
            ['/api/mobile/job-titles', 'job_titles', 'software-engineer'],
            ['/api/mobile/cities', 'cities', 'jeddah'],
        ] as [$endpoint, $table, $expected]) {
            $res = $this->getJson($endpoint)->assertOk();
            $etag = $res->headers->get('ETag');
            $this->assertNotEmpty($etag);
            $this->assertStringContainsString('max-age=86400', (string) $res->headers->get('Cache-Control'));
            $this->assertStringContainsString($expected, (string) $res->getContent());

            $queries = $this->countQueriesMatching(function () use ($endpoint, $etag): void {
                $cached = $this->getJson($endpoint)->assertOk();
                $this->assertSame($etag, $cached->headers->get('ETag'));
            }, $table);
            $this->assertSame(0, $queries, "Expected {$endpoint} to hit cache with 0 {$table} queries.");

            $this->getJson($endpoint, ['If-None-Match' => $etag])
                ->assertStatus(304)
                ->assertHeader('ETag', $etag);

            $this->getJson($endpoint, ['If-None-Match' => 'W/'.$etag])
                ->assertStatus(304);

            $this->getJson($endpoint, ['If-None-Match' => '*'])
                ->assertStatus(304);

            $this->getJson($endpoint, ['If-None-Match' => '"stale-etag"'])
                ->assertOk()
                ->assertHeader('ETag', $etag);
        }
    }

    private function countQueriesMatching(callable $callback, string $needle): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $callback();

            return collect(DB::getQueryLog())
                ->filter(fn (array $entry): bool => str_contains(strtolower($entry['query']), strtolower($needle)))
                ->count();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }
}
