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

        // 3. 'other' requires a non-empty location (422 when missing), and preserves custom foreign location.
        $this->postJson('/api/auth/register', [
            'name' => 'No Location Other',
            'email' => 'other-empty@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'city_code' => 'other',
            'location' => '',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('location');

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

        // Canonical Saudi city_code persists consistent canonical Arabic label even if UI passes English.
        $this->withServerVariables(['REMOTE_ADDR' => '10.10.0.5'])
            ->postJson('/api/auth/register', [
                'name' => 'English UI User',
                'email' => 'en-riyadh@example.com',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'city_code' => 'riyadh',
                'location' => 'Riyadh',
            ])
            ->assertCreated()
            ->assertJsonPath('data.user.city_code', 'riyadh')
            ->assertJsonPath('data.user.location', 'الرياض');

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

        // Selecting a new canonical city updates both city_code and canonical Arabic location.
        $this->putJson('/api/auth/profile', [
            'name' => 'Sara Updated',
            'city_code' => 'khobar',
            'location' => 'Khobar',
        ])
            ->assertOk()
            ->assertJsonPath('data.city_code', 'khobar')
            ->assertJsonPath('data.location', 'الخبر');

        // 'other' requires a non-empty location on profile update too.
        $this->putJson('/api/auth/profile', [
            'name' => 'Sara Updated',
            'city_code' => 'other',
            'location' => '   ',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('location');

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

    public function test_resolver_avoids_false_positives_on_ambiguous_short_names_and_supports_arabic_prefixes(): void
    {
        $this->seed(SaudiCitySeeder::class);

        // Ambiguous short names must NOT trigger Pass-2 containment inside unrelated phrases.
        $falsePositives = [
            'جامعة أم القرى',
            'بدر العتيبي - الرياض', // Note: contains Riyadh too, test isolated phrase next
            'أحمد بدر',
            'حي الدرب الأحمر',
            'عمل ميداني ثار',
        ];
        $this->assertNull(City::resolveFromFreeText('جامعة أم القرى'));
        $this->assertNull(City::resolveFromFreeText('أحمد بدر'));
        $this->assertNull(City::resolveFromFreeText('حي الدرب الأحمر'));
        $this->assertNull(City::resolveFromFreeText('مشروع ثار التجاري'));
        $this->assertSame('riyadh', City::resolveFromFreeText('بدر العتيبي - الرياض')?->code);

        // Exact location strings for those cities STILL resolve via Pass 1.
        $this->assertSame('badr', City::resolveFromFreeText('بدر')?->code);
        $this->assertSame('qura', City::resolveFromFreeText('القرى')?->code);

        // Arabic preposition prefixes including contracted للـ match reliably.
        $this->assertSame('riyadh', City::resolveFromFreeText('متاح للرياض الآن')?->code);
        $this->assertSame('dammam', City::resolveFromFreeText('وظيفة بالدمام')?->code);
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

    public function test_matched_jobs_prioritize_city_and_regional_governorates_and_admin_dashboard_renders_city_report(): void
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

        // Non-hub governorate in Southern region (Baljurashi) must prioritize Southern region jobs!
        $southernUser = User::factory()->create([
            'job_title_id' => $title->id,
            'city_code' => 'baljurashi',
            'location' => 'بلجرشي',
        ]);
        User::factory()->create(['city_code' => 'baljurashi', 'location' => 'بلجرشي']);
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
        $southernJob = JobNews::query()->create([
            'language' => 'ar',
            'title' => 'مهندس برمجيات في الباحة',
            'body' => 'فرصة في المنطقة الجنوبية',
            'job_title_id' => $title->id,
            'category' => 'software',
            'city' => 'baha',
            'is_published' => true,
            'published_at' => now()->subDay(),
        ]);

        Sanctum::actingAs($southernUser);
        $items = $this->getJson('/api/mobile/job-news?preset=matched')
            ->assertOk()
            ->json('data.items');

        $this->assertCount(2, $items);
        $this->assertSame($southernJob->id, $items[0]['id']);

        $byCity = app(DashboardMetrics::class)->usersByCity();
        $this->assertSame('baljurashi', $byCity[0]['city_code']);
        $this->assertSame(2, $byCity[0]['count']);

        $overview = app(DashboardMetrics::class)->compute('7d');
        $this->assertArrayHasKey('users_by_city', $overview);
        $this->assertSame('baljurashi', $overview['users_by_city'][0]['city_code']);

        // Admin overview page renders the city distribution report.
        config(['services.admin.emails' => ['admin@sirati.test']]);
        $admin = User::factory()->create(['email' => 'admin@sirati.test']);
        $this->actingAs($admin)
            ->get('/admin')
            ->assertOk()
            ->assertSee('Users by city')
            ->assertSee('Baljurashi');
    }
}
