<?php

namespace Tests\Feature;

use App\Models\AppLanguage;
use App\Models\AppTranslation;
use App\Models\User;
use App\Services\I18n\ServerText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PerfI18nCacheTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('i18n:import-arb')->assertSuccessful();
        Cache::forget(AppLanguage::ENABLED_CACHE_KEY);
    }

    public function test_second_request_and_server_text_resolution_hit_zero_app_language_queries(): void
    {
        $this->assertFalse(Cache::has(AppLanguage::ENABLED_CACHE_KEY));

        // First API request populates the cache.
        $first = $this->getJson('/api/i18n/languages')->assertOk();
        $this->assertTrue(Cache::has(AppLanguage::ENABLED_CACHE_KEY));

        // Verify cached payload is plain scalar arrays (Redis-safe serialization).
        $cached = Cache::get(AppLanguage::ENABLED_CACHE_KEY);
        $this->assertIsArray($cached);
        $this->assertNotEmpty($cached);
        foreach ($cached as $row) {
            $this->assertIsArray($row);
            foreach ($row as $value) {
                $this->assertTrue($value === null || is_scalar($value), 'Cached AppLanguage rows must contain only scalar/null values.');
            }
        }
        $roundTripped = unserialize(serialize($cached), ['allowed_classes' => false]);
        $this->assertSame($cached, $roundTripped);

        // Second API request hits zero DB queries for app_languages.
        $apiQueries = $this->captureAppLanguageQueries(fn () => $this->getJson('/api/i18n/languages')->assertOk());
        $this->assertSame([], $apiQueries, 'Second /api/i18n/languages request must not query app_languages.');
        $this->assertSame($first->getContent(), $this->getJson('/api/i18n/languages')->getContent());

        // Fresh ServerText instance hits zero DB queries for app_languages and returns proper AppLanguage models.
        $this->app->forgetScopedInstances();
        $serverTextQueries = $this->captureAppLanguageQueries(function (): void {
            $text = app(ServerText::class);
            $this->assertSame('ar', $text->language());
            $this->assertSame('en', $text->contentLanguage('en'));
            $this->assertSame(['ar', 'en'], $text->chain('ar'));
        });
        $this->assertSame([], $serverTextQueries, 'ServerText must reuse cached enabled AppLanguage rows.');
    }

    public function test_create_update_delete_and_bulk_operations_invalidate_cache_immediately(): void
    {
        // Warm cache.
        $this->getJson('/api/i18n/languages')->assertOk();
        $this->assertTrue(Cache::has(AppLanguage::ENABLED_CACHE_KEY));

        // Create (observer: saved).
        $fr = AppLanguage::query()->create([
            'code' => 'fr',
            'name' => 'French',
            'native_name' => 'Français',
            'direction' => 'ltr',
            'fallback_code' => 'en',
            'is_enabled' => true,
            'is_default' => false,
            'sort_order' => 5,
            'version' => 1,
        ]);
        $this->assertFalse(Cache::has(AppLanguage::ENABLED_CACHE_KEY));
        $this->assertContains('fr', array_column($this->getJson('/api/i18n/languages')->json('data'), 'code'));
        $this->assertTrue(Cache::has(AppLanguage::ENABLED_CACHE_KEY));

        // Update via model save (observer: saved).
        $fr->name = 'Français Updated';
        $fr->save();
        $this->assertFalse(Cache::has(AppLanguage::ENABLED_CACHE_KEY));
        $frRow = collect($this->getJson('/api/i18n/languages')->json('data'))->firstWhere('code', 'fr');
        $this->assertSame('Français Updated', $frRow['name']);
        $this->assertTrue(Cache::has(AppLanguage::ENABLED_CACHE_KEY));

        // Bulk update via query builder (bypasses model events).
        AppLanguage::query()->where('code', 'fr')->update(['is_enabled' => false]);
        $this->assertFalse(Cache::has(AppLanguage::ENABLED_CACHE_KEY));
        $this->assertNotContains('fr', array_column($this->getJson('/api/i18n/languages')->json('data'), 'code'));

        // Re-enable via bulk update and verify ServerText picks it up immediately.
        AppLanguage::query()->where('code', 'fr')->update(['is_enabled' => true]);
        $this->assertFalse(Cache::has(AppLanguage::ENABLED_CACHE_KEY));
        AppTranslation::query()->create(['language_code' => 'fr', 'key' => 'serverJobsTitle', 'value' => 'Emplois FR']);
        $this->app->forgetScopedInstances();
        $this->assertSame('Emplois FR', app(ServerText::class)->get('serverJobsTitle', [], 'fr'));

        // Bulk delete via query builder.
        $this->assertTrue(Cache::has(AppLanguage::ENABLED_CACHE_KEY));
        AppLanguage::query()->where('code', 'fr')->delete();
        $this->assertFalse(Cache::has(AppLanguage::ENABLED_CACHE_KEY));
        $this->assertNotContains('fr', array_column($this->getJson('/api/i18n/languages')->json('data'), 'code'));

        // Model delete (observer: deleted).
        $es = AppLanguage::query()->create([
            'code' => 'es',
            'name' => 'Spanish',
            'native_name' => 'Español',
            'direction' => 'ltr',
            'fallback_code' => 'en',
            'is_enabled' => true,
            'is_default' => false,
            'sort_order' => 6,
            'version' => 1,
        ]);
        $this->getJson('/api/i18n/languages')->assertOk();
        $this->assertTrue(Cache::has(AppLanguage::ENABLED_CACHE_KEY));
        $es->delete();
        $this->assertFalse(Cache::has(AppLanguage::ENABLED_CACHE_KEY));
        $this->assertNotContains('es', array_column($this->getJson('/api/i18n/languages')->json('data'), 'code'));
    }

    public function test_admin_bulk_default_switch_and_destroy_invalidate_cache(): void
    {
        $admin = User::factory()->create();
        AppLanguage::query()->create([
            'code' => 'fr',
            'name' => 'French',
            'native_name' => 'Français',
            'direction' => 'ltr',
            'fallback_code' => 'en',
            'is_enabled' => true,
            'is_default' => false,
            'sort_order' => 3,
            'version' => 1,
        ]);

        // Warm cache.
        $before = $this->getJson('/api/i18n/languages')->assertOk();
        $this->assertSame('ar', $before->json('default'));
        $this->assertTrue(Cache::has(AppLanguage::ENABLED_CACHE_KEY));

        // Switch default to 'en' (triggers bulk update on all other rows).
        $this->actingAs($admin)
            ->patch(route('admin.languages.update', 'en'), ['is_default' => true])
            ->assertRedirect(route('admin.languages.index'));

        $this->assertFalse(Cache::has(AppLanguage::ENABLED_CACHE_KEY));
        $afterSwitch = $this->getJson('/api/i18n/languages')->assertOk();
        $this->assertSame('en', $afterSwitch->json('default'));
        $this->assertNotSame($before->headers->get('ETag'), $afterSwitch->headers->get('ETag'));

        // Destroy 'fr' via admin controller.
        $this->assertTrue(Cache::has(AppLanguage::ENABLED_CACHE_KEY));
        $this->actingAs($admin)
            ->delete(route('admin.languages.destroy', 'fr'))
            ->assertRedirect(route('admin.languages.index'));

        $this->assertFalse(Cache::has(AppLanguage::ENABLED_CACHE_KEY));
        $this->assertNotContains('fr', array_column($this->getJson('/api/i18n/languages')->json('data'), 'code'));
    }

    public function test_languages_endpoint_returns_identical_json_etag_cache_control_and_304(): void
    {
        AppLanguage::query()->create([
            'code' => 'fr',
            'name' => 'French',
            'native_name' => 'Français',
            'direction' => 'ltr',
            'fallback_code' => 'en',
            'is_enabled' => true,
            'sort_order' => 0,
            'version' => 2,
        ]);
        AppLanguage::query()->create([
            'code' => 'de',
            'name' => 'German',
            'native_name' => 'Deutsch',
            'direction' => 'ltr',
            'is_enabled' => false,
            'sort_order' => 0,
            'version' => 1,
        ]);

        $expectedLanguages = AppLanguage::query()->enabled()->ordered()->get();
        $expectedDefault = $expectedLanguages->firstWhere('is_default', true) ?? $expectedLanguages->first();
        $expectedPayload = [
            'default' => $expectedDefault?->code,
            'data' => $expectedLanguages->map(fn (AppLanguage $language) => [
                'code' => $language->code,
                'name' => $language->name,
                'native_name' => $language->native_name,
                'direction' => $language->direction,
                'fallback' => $language->effectiveFallback(),
                'version' => (int) $language->version,
            ])->values()->all(),
        ];
        $expectedJson = json_encode($expectedPayload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $response = $this->getJson('/api/i18n/languages')->assertOk();
        $this->assertSame($expectedJson, $response->getContent());

        $etag = (string) $response->headers->get('ETag');
        $this->assertMatchesRegularExpression('/^"[a-z0-9-]+-[0-9a-f]+"$/', $etag);

        $maxAge = (int) config('i18n.strings_max_age', 300);
        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('public', $cacheControl);
        $this->assertStringContainsString("max-age={$maxAge}", $cacheControl);

        // Matching If-None-Match variants return 304 with empty body and matching headers.
        foreach ([$etag, 'W/'.$etag, '"stale-1", '.$etag, '*'] as $header) {
            $notModified = $this->get('/api/i18n/languages', ['If-None-Match' => $header]);
            $notModified->assertStatus(304);
            $this->assertSame('', $notModified->getContent());
            $notModified->assertHeader('ETag', $etag);
            $this->assertStringContainsString('public', (string) $notModified->headers->get('Cache-Control'));
            $this->assertStringContainsString("max-age={$maxAge}", (string) $notModified->headers->get('Cache-Control'));
        }

        // Non-matching ETag returns 200 with full body.
        $this->get('/api/i18n/languages', ['If-None-Match' => '"languages-0000000000000000"'])
            ->assertOk()
            ->assertHeader('ETag', $etag);

        // Mutating any field in the payload changes the ETag and defeats the old If-None-Match.
        AppLanguage::query()->where('code', 'fr')->firstOrFail()->update(['name' => 'French (FR)']);
        $updated = $this->get('/api/i18n/languages', ['If-None-Match' => $etag])->assertOk();
        $this->assertNotSame($etag, $updated->headers->get('ETag'));
        $this->assertSame('French (FR)', collect($updated->json('data'))->firstWhere('code', 'fr')['name']);
    }

    public function test_db_failure_still_falls_back_to_bundled_arb_without_caching_empty(): void
    {
        $arbAr = json_decode((string) file_get_contents(resource_path('i18n/app_ar.arb')), true, 512, JSON_THROW_ON_ERROR);
        $arbEn = json_decode((string) file_get_contents(resource_path('i18n/app_en.arb')), true, 512, JSON_THROW_ON_ERROR);

        Schema::drop('app_languages');
        Cache::forget(AppLanguage::ENABLED_CACHE_KEY);
        $this->app->forgetScopedInstances();

        $text = app(ServerText::class);
        $this->assertSame($arbAr['serverJobsTitle'], $text->get('serverJobsTitle', [], 'ar'));
        $this->assertSame($arbEn['serverJobsTitle'], $text->get('serverJobsTitle', [], 'en'));
        $this->assertFalse(Cache::has(AppLanguage::ENABLED_CACHE_KEY));
    }

    /**
     * @param  callable(): void  $callback
     * @return list<string>
     */
    private function captureAppLanguageQueries(callable $callback): array
    {
        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            if (str_contains(strtolower($query->sql), 'app_languages')) {
                $queries[] = $query->sql;
            }
        });

        try {
            $callback();
        } finally {
            DB::flushQueryLog();
        }

        return $queries;
    }
}
