<?php

namespace Tests\Feature;

use App\Models\City;
use App\Models\JobNews;
use App\Models\JobTitle;
use App\Models\User;
use App\Services\Admin\DashboardMetrics;
use App\Services\Jobs\SaudiCities;
use Database\Seeders\SaudiCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SaudiCitiesAndUserCityTest extends TestCase
{
    use RefreshDatabase;

    public function test_saudi_city_seeder_covers_all_regions_provinces_and_canonical_codes_idempotently(): void
    {
        $this->seed(SaudiCitySeeder::class);
        $firstCount = City::query()->count();

        // Running twice must remain idempotent.
        $this->seed(SaudiCitySeeder::class);
        $this->assertSame($firstCount, City::query()->count());
        $this->assertGreaterThanOrEqual(90, $firstCount);

        // Every region + 'other' is populated.
        foreach (array_merge(SaudiCities::REGIONS, ['other']) as $region) {
            $this->assertTrue(
                City::query()->active()->where('region', $region)->exists(),
                "Expected at least one active city in region {$region}"
            );
        }

        // All 13 Saudi administrative provinces are covered.
        $provinces = City::query()
            ->whereNotNull('province_en')
            ->distinct()
            ->pluck('province_en')
            ->all();
        $this->assertCount(13, $provinces, 'All 13 Saudi administrative provinces must be seeded');

        // 100% of SaudiCities::CITIES codes must exist in cities.code.
        $seededCodes = City::query()->pluck('code')->all();
        foreach (array_keys(SaudiCities::CITIES) as $code) {
            $this->assertContains($code, $seededCodes, "Missing canonical SaudiCities code {$code}");
        }
    }

    public function test_mobile_cities_endpoint_returns_only_active_ordered_cities(): void
    {
        $this->seed(SaudiCitySeeder::class);
        Cache::flush();

        City::query()->create([
            'code' => 'inactive_test_city',
            'name_ar' => 'مدينة معطلة',
            'name_en' => 'Inactive City',
            'region' => 'central',
            'is_active' => false,
            'sort_order' => 1,
        ]);

        $response = $this->getJson('/api/mobile/cities')->assertOk();
        $items = $response->json('data');

        $this->assertIsArray($items);
        $this->assertGreaterThanOrEqual(90, count($items));

        $codes = array_column($items, 'code');
        $this->assertNotContains('inactive_test_city', $codes);

        // sort_order ascending, with major hub riyadh near the top and 'other' at the end.
        $orders = array_column($items, 'sort_order');
        $sorted = $orders;
        sort($sorted);
        $this->assertSame($sorted, $orders);
        $this->assertSame('riyadh', $items[0]['code']);
        $this->assertSame('other', $items[count($items) - 1]['code']);
    }

    public function test_register_accepts_canonical_city_code_other_and_legacy_free_text(): void
    {
        Notification::fake();
        $this->seed(SaudiCitySeeder::class);

        // 1. Canonical city_code auto-populates Arabic location when location is omitted.
        $this->postJson('/api/auth/register', [
            'name' => 'Amina',
            'email' => 'amina@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'city_code' => 'buraidah',
        ])
            ->assertCreated()
            ->assertJsonPath('data.user.city_code', 'buraidah')
            ->assertJsonPath('data.user.location', 'بريدة')
            ->assertJsonPath('data.user.city.name_en', 'Buraidah')
            ->assertJsonPath('data.user.city.region', 'central');

        // 2. Invalid or inactive city_code fails validation (422).
        City::query()->where('code', 'afif')->update(['is_active' => false]);
        foreach (['unknown_city_xyz', 'afif'] as $badCode) {
            $this->postJson('/api/auth/register', [
                'name' => 'Bad City',
                'email' => "bad-{$badCode}@example.com",
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'city_code' => $badCode,
            ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('city_code');
        }

        // 3. 'other' preserves custom foreign location.
        $this->postJson('/api/auth/register', [
            'name' => 'Global User',
            'email' => 'global@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'city_code' => 'other',
            'location' => 'Dubai, UAE',
        ])
            ->assertCreated()
            ->assertJsonPath('data.user.city_code', 'other')
            ->assertJsonPath('data.user.location', 'Dubai, UAE')
            ->assertJsonPath('data.user.city.region', 'other');

        // 4. Legacy clients sending only free-text location still resolve city_code cleanly.
        $legacyCases = [
            ['text' => 'جده', 'expected_code' => 'jeddah'],
            ['text' => 'الاحساء - الشرقية', 'expected_code' => 'ahsa'],
            ['text' => 'Riyadh, Saudi Arabia', 'expected_code' => 'riyadh'],
            ['text' => 'خميس مشيط، عسير', 'expected_code' => 'khamis_mushait'],
        ];
        foreach ($legacyCases as $idx => $case) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.10.0.'.($idx + 10)])
                ->postJson('/api/auth/register', [
                    'name' => "Legacy {$idx}",
                    'email' => "legacy-{$idx}@example.com",
                    'password' => 'password123',
                    'password_confirmation' => 'password123',
                    'location' => $case['text'],
                ])
                ->assertCreated()
                ->assertJsonPath('data.user.city_code', $case['expected_code'])
                ->assertJsonPath('data.user.location', $case['text']);
        }
    }

    public function test_update_profile_handles_city_selection_omission_legacy_and_clear(): void
    {
        $this->seed(SaudiCitySeeder::class);

        $user = User::factory()->create([
            'city_code' => 'dammam',
            'location' => 'الدمام',
        ]);
        Sanctum::actingAs($user);

        // Omitting both keeps saved city_code and location intact.
        $this->putJson('/api/auth/profile', [
            'name' => 'Sara Updated',
        ])
            ->assertOk()
            ->assertJsonPath('data.city_code', 'dammam')
            ->assertJsonPath('data.location', 'الدمام');

        // Selecting a new canonical city updates both city_code and location.
        $this->putJson('/api/auth/profile', [
            'name' => 'Sara Updated',
            'city_code' => 'khobar',
        ])
            ->assertOk()
            ->assertJsonPath('data.city_code', 'khobar')
            ->assertJsonPath('data.location', 'الخبر');

        // Clearing sets both to null.
        $this->putJson('/api/auth/profile', [
            'name' => 'Sara Updated',
            'city_code' => null,
            'location' => null,
        ])
            ->assertOk()
            ->assertJsonPath('data.city_code', null)
            ->assertJsonPath('data.location', null);

        // Legacy location-only update resolves city_code.
        $this->putJson('/api/auth/profile', [
            'name' => 'Sara Updated',
            'location' => 'المدينة المنورة',
        ])
            ->assertOk()
            ->assertJsonPath('data.city_code', 'medina')
            ->assertJsonPath('data.location', 'المدينة المنورة');
    }

    public function test_backfill_command_dry_run_and_apply(): void
    {
        $this->seed(SaudiCitySeeder::class);

        $riyadhUser = User::factory()->create(['location' => 'الرياض، السعودية', 'city_code' => null]);
        $jeddahUser = User::factory()->create(['location' => 'Jeddah', 'city_code' => null]);
        $foreignUser = User::factory()->create(['location' => 'London, UK', 'city_code' => null]);
        $alreadySet = User::factory()->create(['location' => 'مكة', 'city_code' => 'taif']);

        $this->artisan('users:backfill-cities', ['--dry-run' => true])->assertExitCode(0);
        $this->assertNull($riyadhUser->fresh()->city_code);
        $this->assertNull($jeddahUser->fresh()->city_code);

        $this->artisan('users:backfill-cities')->assertExitCode(0);
        $this->assertSame('riyadh', $riyadhUser->fresh()->city_code);
        $this->assertSame('jeddah', $jeddahUser->fresh()->city_code);
        $this->assertNull($foreignUser->fresh()->city_code);
        // Existing city_code preserved unless --overwrite is passed.
        $this->assertSame('taif', $alreadySet->fresh()->city_code);
    }

    public function test_matched_jobs_prioritize_users_canonical_city_code_and_admin_metrics_count_cities(): void
    {
        $this->seed(SaudiCitySeeder::class);

        $title = JobTitle::query()->create([
            'slug' => 'software-engineer',
            'name_ar' => 'مهندس برمجيات',
            'name_en' => 'Software Engineer',
            'category' => 'software',
            'keywords' => ['software'],
            'is_active' => true,
            'sort_order' => 1,
        ]);

        // User is in Buraidah (Qassim hub), with NO location text fallback.
        $user = User::factory()->create([
            'job_title_id' => $title->id,
            'city_code' => 'buraidah',
            'location' => null,
        ]);
        User::factory()->create(['city_code' => 'buraidah', 'location' => 'بريدة']);
        User::factory()->create(['city_code' => 'jeddah', 'location' => 'جدة']);

        JobNews::query()->create([
            'language' => 'ar',
            'title' => 'مهندس برمجيات في الدمام',
            'body' => 'فرصة في الدمام',
            'job_title_id' => $title->id,
            'category' => 'software',
            'city' => 'dammam',
            'is_published' => true,
            'published_at' => now(),
        ]);
        $qassimJob = JobNews::query()->create([
            'language' => 'ar',
            'title' => 'مهندس برمجيات في القصيم',
            'body' => 'فرصة في بريدة',
            'job_title_id' => $title->id,
            'category' => 'software',
            'city' => 'qassim',
            'is_published' => true,
            'published_at' => now()->subDay(),
        ]);

        Sanctum::actingAs($user);
        $items = $this->getJson('/api/mobile/job-news?preset=matched')
            ->assertOk()
            ->json('data.items');

        $this->assertCount(2, $items);
        $this->assertSame($qassimJob->id, $items[0]['id']);

        $byCity = app(DashboardMetrics::class)->usersByCity();
        $this->assertSame('buraidah', $byCity[0]['city_code']);
        $this->assertSame(2, $byCity[0]['count']);
    }
}
