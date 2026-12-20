<?php

namespace Tests\Feature;

use App\Models\City;
use App\Models\JobNews;
use App\Models\UnmappedCity;
use App\Services\Cities\CityResolver;
use App\Services\Notifications\CityInferenceService;
use Database\Seeders\SaudiCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CityResolverTest extends TestCase
{
    use RefreshDatabase;

    private CityResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = app(CityResolver::class);
        $this->resolver->flushCache();
    }

    public function test_seeder_populates_regions_metros_remote_and_round_trips_every_city_invariant(): void
    {
        $this->seed(SaudiCitySeeder::class);
        $this->resolver->flushCache();

        $activeCities = City::query()->active()->where('slug', '!=', 'other')->get();
        $this->assertGreaterThanOrEqual(90, $activeCities->count());

        // All 13 Saudi administrative region slugs + remote must be present.
        $regionSlugs = $activeCities->pluck('region_slug')->unique()->all();
        foreach (array_values(SaudiCitySeeder::PROVINCE_REGION_SLUGS) as $expectedRegion) {
            $this->assertContains($expectedRegion, $regionSlugs, "Missing region_slug {$expectedRegion}");
        }
        $this->assertContains('remote', $regionSlugs);

        // Every active city has code === slug and resolves back to itself from slug, name_ar, and name_en.
        foreach ($activeCities as $city) {
            $this->assertSame($city->code, $city->slug);
            $this->assertSame($city->slug, $this->resolver->resolveSingle($city->slug, false), "Slug failed: {$city->slug}");
            $this->assertSame($city->slug, $this->resolver->resolveSingle($city->name_ar, false), "Arabic name failed: {$city->name_ar}");
            $this->assertSame($city->slug, $this->resolver->resolveSingle($city->name_en, false), "English name failed: {$city->name_en}");
        }
    }

    public function test_resolver_falls_back_gracefully_when_cities_table_is_empty(): void
    {
        $this->assertSame(0, City::query()->count());

        $this->assertSame(['riyadh', 'jeddah'], $this->resolver->resolve('Riyadh / جدة'));
        $this->assertContains('khobar', $this->resolver->metroSiblings('dammam'));
        $this->assertSame(['remote'], $this->resolver->resolve('عن بُعد'));
    }

    public function test_normalization_invariants_across_diacritics_hamza_tatweel_al_prefix_and_country_noise(): void
    {
        $this->seed(SaudiCitySeeder::class);
        $this->resolver->flushCache();

        $cases = [
            'الـرِّيَاضُ' => 'riyadh',
            'رياض، المملكة العربية السعودية' => 'riyadh',
            'Riyadh, Saudi Arabia' => 'riyadh',
            'RIYADH - KSA' => 'riyadh',
            'أَبْهَا، السعودية' => 'abha',
            'ابها' => 'abha',
            'الأحساء' => 'ahsa',
            'احساء' => 'ahsa',
            'الهُفُوف' => 'ahsa',
            'Al-Ahsa, Saudi Arabia' => 'ahsa',
            'مكّة المكرّمة' => 'mecca',
            'مكه' => 'mecca',
            'Makkah, KSA' => 'mecca',
            'المدينـة المنـوّرة' => 'medina',
            'مدينه منوره' => 'medina',
            'Madinah, Saudi Arabia' => 'medina',
            'جِدَّه' => 'jeddah',
            'Al-Khobar, Saudi Arabia' => 'khobar',
            'خبر' => 'khobar',
            'العُلا' => 'alula',
            'Al-Ula, KSA' => 'alula',
            'عن بُعد' => 'remote',
            'عن بعد' => 'remote',
            'Work From Home' => 'remote',
        ];

        foreach ($cases as $raw => $expected) {
            $this->assertSame(
                $expected,
                $this->resolver->resolveSingle($raw),
                "Failed normalizing/resolving [{$raw}]"
            );

            // Idempotence invariant: normalize(normalize(x)) === normalize(x).
            $once = $this->resolver->normalize($raw);
            $twice = $this->resolver->normalize($once);
            $this->assertSame($once, $twice, "normalize() must be idempotent for [{$raw}]");
        }

        // None of the valid cases (nor their country suffixes) should pollute unmapped_cities.
        $this->assertSame(0, UnmappedCity::query()->count());
    }

    public function test_multi_city_splitting_deduplication_and_hyphenated_names(): void
    {
        $this->seed(SaudiCitySeeder::class);
        $this->resolver->flushCache();

        $this->assertSame(['riyadh', 'jeddah', 'dammam'], $this->resolver->resolve('Riyadh / Jeddah, Dammam'));
        $this->assertSame(['riyadh', 'khobar', 'mecca'], $this->resolver->resolve('الرياض، الخبر | مكة المكرمة'));
        $this->assertSame(['abha', 'khamis_mushait'], $this->resolver->resolve('أبها و خميس مشيط'));
        $this->assertSame(['tabuk', 'neom', 'hail'], $this->resolver->resolve('Tabuk and NEOM & Hail'));
        $this->assertSame(['riyadh', 'jeddah'], $this->resolver->resolve('Riyadh-Jeddah'));
        $this->assertSame(['khobar', 'ahsa'], $this->resolver->resolve('Al-Khobar / Al-Ahsa'));
        $this->assertSame(['riyadh'], $this->resolver->resolve('الرياض / Riyadh / رياض, KSA'));
        $this->assertSame([], $this->resolver->resolve('Saudi Arabia'));
        $this->assertSame([], $this->resolver->resolve('المملكة العربية السعودية'));
        $this->assertSame([], $this->resolver->resolve('   '));

        $this->assertSame(0, UnmappedCity::query()->count());
    }

    public function test_unmapped_cities_are_recorded_and_incremented_on_repeat_encounters(): void
    {
        $this->seed(SaudiCitySeeder::class);
        $this->resolver->flushCache();

        $this->assertSame(['riyadh'], $this->resolver->resolve('Riyadh / AtlantisX'));
        $this->assertSame([], $this->resolver->resolve('AtlantisX'));
        $this->assertSame(['jeddah'], $this->resolver->resolve('AtlantisX | Jeddah | NowhereLand'));

        $atlantis = UnmappedCity::query()->where('raw_value', 'AtlantisX')->first();
        $this->assertNotNull($atlantis);
        $this->assertSame(3, $atlantis->occurrences);
        $this->assertNotNull($atlantis->last_seen_at);
        $this->assertNull($atlantis->resolved_city_slug);

        $nowhere = UnmappedCity::query()->where('raw_value', 'NowhereLand')->first();
        $this->assertNotNull($nowhere);
        $this->assertSame(1, $nowhere->occurrences);
    }

    public function test_metro_and_region_siblings_are_symmetric_and_cache_flush_reflects_db_changes(): void
    {
        $this->seed(SaudiCitySeeder::class);
        $this->resolver->flushCache();

        $easternSiblings = $this->resolver->metroSiblings('dammam');
        $this->assertNotContains('dammam', $easternSiblings);
        foreach (['khobar', 'dhahran', 'qatif', 'jubail'] as $expected) {
            $this->assertContains($expected, $easternSiblings);
            // Symmetry invariant.
            $this->assertContains('dammam', $this->resolver->metroSiblings($expected));
        }

        $makkahSiblings = $this->resolver->metroSiblings('jeddah');
        $this->assertContains('mecca', $makkahSiblings);
        $this->assertContains('taif', $makkahSiblings);
        $this->assertNotContains('jeddah', $makkahSiblings);

        $asirSiblings = $this->resolver->metroSiblings('abha');
        $this->assertContains('khamis_mushait', $asirSiblings);
        $this->assertContains('abha', $this->resolver->metroSiblings('khamis_mushait'));

        $qassimSiblings = $this->resolver->regionSiblings('buraidah');
        $this->assertContains('unaizah', $qassimSiblings);
        $this->assertContains('qassim', $qassimSiblings);
        $this->assertNotContains('buraidah', $qassimSiblings);
        $this->assertContains('buraidah', $this->resolver->regionSiblings('unaizah'));

        $this->assertSame([], $this->resolver->metroSiblings('remote'));
        $this->assertSame([], $this->resolver->regionSiblings('remote'));

        // Cache flush picks up newly inserted city immediately.
        City::query()->create([
            'slug' => 'qiddiya',
            'name_ar' => 'القدية',
            'name_en' => 'Qiddiya',
            'region' => 'central',
            'region_slug' => 'riyadh_region',
            'metro_slug' => 'riyadh_metro',
            'aliases' => ['القدية', 'qiddiya'],
            'sort_weight' => 350,
            'is_active' => true,
        ]);

        $this->resolver->flushCache();
        $this->assertSame('qiddiya', $this->resolver->resolveSingle('القدية'));
        $this->assertContains('qiddiya', $this->resolver->metroSiblings('riyadh'));
    }

    public function test_job_news_saving_hook_and_backfill_command_populate_city_raw_and_city_slugs(): void
    {
        $this->seed(SaudiCitySeeder::class);
        $this->resolver->flushCache();

        // 1. Model saving hook on create + remote flag.
        $job = JobNews::query()->create([
            'language' => 'ar',
            'title' => 'مهندس برمجيات',
            'company' => 'شركة تقنية',
            'body' => 'تفاصيل الوظيفة',
            'location' => 'الرياض / جدة',
            'is_remote' => true,
            'is_published' => true,
        ]);

        $this->assertSame('الرياض / جدة', $job->city_raw);
        $this->assertSame(['riyadh', 'jeddah', 'remote'], $job->city_slugs);

        // 2. Updating city re-resolves city_raw and city_slugs.
        $job->update(['city' => 'الخبر - الدمام', 'is_remote' => false]);
        $job->refresh();
        $this->assertSame('الخبر - الدمام', $job->city_raw);
        $this->assertSame(['khobar', 'dammam'], $job->city_slugs);

        // 3. Legacy rows inserted directly via DB (bypassing Eloquent) are backfilled by cities:backfill-jobs.
        $legacyId1 = DB::table('job_news')->insertGetId([
            'language' => 'en',
            'title' => 'Backend Engineer',
            'company' => 'Acme SA',
            'body' => 'Job description',
            'location' => 'Al-Khobar, Saudi Arabia',
            'city' => null,
            'city_raw' => null,
            'city_slugs' => null,
            'is_remote' => false,
            'is_published' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $legacyId2 = DB::table('job_news')->insertGetId([
            'language' => 'ar',
            'title' => 'مصمم منتجات',
            'company' => 'ستوديو رقمي',
            'body' => 'وصف الوظيفة',
            'location' => 'أبها و خميس مشيط',
            'city' => null,
            'city_raw' => null,
            'city_slugs' => null,
            'is_remote' => true,
            'is_published' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Dry run does not mutate DB.
        $this->artisan('cities:backfill-jobs', ['--chunk' => 1, '--dry-run' => true])
            ->assertSuccessful();
        $this->assertNull(JobNews::query()->find($legacyId1)?->city_slugs);

        // Actual backfill populates both rows across chunks.
        $this->artisan('cities:backfill-jobs', ['--chunk' => 1])
            ->assertSuccessful();

        $backfilled1 = JobNews::query()->findOrFail($legacyId1);
        $this->assertSame('Al-Khobar, Saudi Arabia', $backfilled1->city_raw);
        $this->assertSame(['khobar'], $backfilled1->city_slugs);

        $backfilled2 = JobNews::query()->findOrFail($legacyId2);
        $this->assertSame('أبها و خميس مشيط', $backfilled2->city_raw);
        $this->assertSame(['abha', 'khamis_mushait', 'remote'], $backfilled2->city_slugs);
    }

    public function test_api_cities_endpoint_returns_active_cities_ordered_by_weight_desc_then_name_en_asc(): void
    {
        $this->seed(SaudiCitySeeder::class);
        $this->resolver->flushCache();

        City::query()->create([
            'slug' => 'inactive_ghost_city',
            'name_ar' => 'مدينة غير نشطة',
            'name_en' => 'AAA Inactive City',
            'region' => 'central',
            'region_slug' => 'riyadh_region',
            'metro_slug' => null,
            'sort_weight' => 9999,
            'is_active' => false,
        ]);

        $response = $this->getJson('/api/cities')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    '*' => ['slug', 'name_ar', 'name_en', 'region_slug', 'metro_slug'],
                ],
            ]);

        $items = $response->json('data');
        $this->assertIsArray($items);
        $this->assertGreaterThanOrEqual(90, count($items));

        $slugs = array_column($items, 'slug');
        $this->assertNotContains('inactive_ghost_city', $slugs);
        $this->assertSame('riyadh', $slugs[0]);
        $this->assertContains('remote', $slugs);

        // Verify ordering invariant: sort_weight DESC, then name_en ASC across all returned items.
        $weightsBySlug = City::query()->active()->pluck('sort_weight', 'slug')->all();
        for ($i = 1; $i < count($items); $i++) {
            $prev = $items[$i - 1];
            $curr = $items[$i];
            $prevWeight = (int) $weightsBySlug[$prev['slug']];
            $currWeight = (int) $weightsBySlug[$curr['slug']];

            $this->assertGreaterThanOrEqual(
                $currWeight,
                $prevWeight,
                "Expected {$prev['slug']} ({$prevWeight}) >= {$curr['slug']} ({$currWeight})"
            );

            if ($prevWeight === $currWeight) {
                $this->assertLessThanOrEqual(
                    0,
                    strcmp($prev['name_en'], $curr['name_en']),
                    "Expected {$prev['name_en']} <= {$curr['name_en']} for equal sort_weight {$prevWeight}"
                );
            }
        }
    }

    public function test_mobile_job_news_filters_by_city_slugs_aliases_and_remote_flag(): void
    {
        $this->seed(SaudiCitySeeder::class);
        $this->resolver->flushCache();

        $multiCityJob = JobNews::query()->create([
            'language' => 'ar',
            'title' => 'مهندس بيانات',
            'company' => 'شركة السحابة',
            'body' => 'وظيفة في أكثر من مدينة',
            'location' => 'الرياض / جدة',
            'city' => null,
            'external_source' => 'workable',
            'is_remote' => false,
            'is_published' => true,
        ]);

        $remoteJob = JobNews::query()->create([
            'language' => 'en',
            'title' => 'Remote Flutter Developer',
            'company' => 'Remote Labs',
            'body' => 'Work from anywhere in KSA',
            'location' => 'Saudi Arabia',
            'city' => null,
            'external_source' => 'workable',
            'is_remote' => true,
            'is_published' => true,
        ]);

        $dammamOnlyJob = JobNews::query()->create([
            'language' => 'en',
            'title' => 'Site Reliability Engineer',
            'company' => 'Eastern Corp',
            'body' => 'On-site in Dammam',
            'location' => 'Dammam',
            'city' => 'dammam',
            'external_source' => 'workable',
            'is_remote' => false,
            'is_published' => true,
        ]);

        // Legacy remote job inserted directly with null city_slugs.
        $legacyRemoteId = DB::table('job_news')->insertGetId([
            'language' => 'en',
            'title' => 'Legacy Remote QA',
            'company' => 'Legacy Inc',
            'body' => 'Remote QA role',
            'location' => 'Saudi Arabia',
            'city' => null,
            'city_raw' => null,
            'city_slugs' => null,
            'external_source' => 'workable',
            'is_remote' => true,
            'is_published' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 1. Multi-city job is found when filtering by either canonical slug or Arabic/English alias.
        foreach (['jeddah', 'جدة', 'riyadh'] as $cityQuery) {
            $ids = collect($this->getJson('/api/mobile/job-news?city='.urlencode($cityQuery))->assertOk()->json('data.items'))
                ->pluck('id')
                ->all();

            $this->assertContains($multiCityJob->id, $ids, "Expected multi-city job for city={$cityQuery}");
            $this->assertNotContains($dammamOnlyJob->id, $ids, "Did not expect Dammam job for city={$cityQuery}");
        }

        // 2. Remote filter matches both normalized city_slugs=['remote'] and legacy is_remote=true rows.
        $remoteIds = collect($this->getJson('/api/mobile/job-news?city=remote')->assertOk()->json('data.items'))
            ->pluck('id')
            ->all();

        $this->assertContains($remoteJob->id, $remoteIds);
        $this->assertContains($legacyRemoteId, $remoteIds);
        $this->assertNotContains($dammamOnlyJob->id, $remoteIds);
        $this->assertNotContains($multiCityJob->id, $remoteIds);
    }

    public function test_c1_oxford_comma_and_arabic_attached_waw_splitting_preserves_waw_prefixed_cities(): void
    {
        $this->seed(SaudiCitySeeder::class);
        $this->resolver->flushCache();

        // Oxford comma and English/Arabic conjunction variants.
        $this->assertSame(['riyadh', 'jeddah', 'dammam'], $this->resolver->resolve('Riyadh, Jeddah, and Dammam'));
        $this->assertSame(['mecca', 'medina'], $this->resolver->resolve('Mecca, and Medina'));
        $this->assertSame(['abha', 'tabuk', 'hail'], $this->resolver->resolve('Abha, Tabuk, AND Hail'));
        $this->assertSame(['riyadh', 'jeddah'], $this->resolver->resolve('الرياض، و جدة'));
        $this->assertSame(['riyadh', 'jeddah', 'dammam'], $this->resolver->resolve('الرياض، وجدة، والدمام'));

        // Arabic attached conjunction `و` across pairs, triples, and waw-prefixed cities.
        $this->assertSame(['riyadh', 'jeddah'], $this->resolver->resolve('الرياض وجدة'));
        $this->assertSame(['dammam', 'khobar'], $this->resolver->resolve('الدمام والخبر'));
        $this->assertSame(['abha', 'khamis_mushait'], $this->resolver->resolve('أبها وخميس مشيط'));
        $this->assertSame(['riyadh', 'jeddah', 'dammam'], $this->resolver->resolve('الرياض وجدة والدمام'));
        $this->assertSame(['riyadh', 'wadi_aldawasir'], $this->resolver->resolve('الرياض ووادي الدواسر'));
        $this->assertSame(['wadi_aldawasir', 'jeddah'], $this->resolver->resolve('وادي الدواسر وجدة'));

        // Invariant: every seeded city whose Arabic name starts with `و` or `الو` resolves intact.
        $wawCities = City::query()
            ->active()
            ->where('slug', '!=', 'other')
            ->get()
            ->filter(fn (City $c): bool => str_starts_with($c->name_ar, 'و') || str_starts_with($c->name_ar, 'الو'));

        $this->assertNotEmpty($wawCities);
        foreach ($wawCities as $city) {
            $this->assertSame([$city->slug], $this->resolver->resolve($city->name_ar), "Waw-prefixed city fractured: {$city->name_ar}");
        }

        // None of the valid inputs should pollute unmapped_cities.
        $this->assertSame(0, UnmappedCity::query()->count());
    }

    public function test_c2_parenthesized_and_punctuated_saudi_country_noise_normalizes_without_unmapped_pollution(): void
    {
        $this->seed(SaudiCitySeeder::class);
        $this->resolver->flushCache();

        $cases = [
            'Riyadh (Saudi Arabia)' => ['riyadh'],
            'الرياض (السعودية)' => ['riyadh'],
            'Riyadh, Saudi Arabia.' => ['riyadh'],
            'Jeddah [KSA]' => ['jeddah'],
            'الخبر (المملكة العربية السعودية).' => ['khobar'],
            'Riyadh, Jeddah, Saudi Arabia.' => ['riyadh', 'jeddah'],
            'Saudi Arabia.' => [],
            '(KSA)' => [],
        ];

        foreach ($cases as $raw => $expected) {
            $this->assertSame($expected, $this->resolver->resolve($raw), "Failed resolving [{$raw}]");

            $once = $this->resolver->normalize($raw);
            $twice = $this->resolver->normalize($once);
            $this->assertSame($once, $twice, "normalize() must be idempotent for [{$raw}]");
        }

        $this->assertSame(0, UnmappedCity::query()->count());
    }

    public function test_c3_and_c6_city_resolve_from_free_text_handles_all_underscore_codes_and_defers_remote(): void
    {
        $this->seed(SaudiCitySeeder::class);

        // C3 invariant: every active city with an underscore in its canonical code resolves back to itself.
        $underscoreCities = City::query()
            ->active()
            ->get()
            ->filter(fn (City $c): bool => str_contains($c->code, '_'));

        $this->assertGreaterThanOrEqual(13, $underscoreCities->count());
        foreach ($underscoreCities as $city) {
            $this->assertSame(
                $city->code,
                City::resolveFromFreeText($city->code)?->code,
                "Underscore code failed resolveFromFreeText: {$city->code}"
            );
            $this->assertSame(
                $city->code,
                City::resolveFromFreeText(strtoupper($city->code))?->code,
                "Uppercase underscore code failed resolveFromFreeText: {$city->code}"
            );
        }

        // C6 invariant: physical city + remote phrase resolves to the physical city, not 'remote'.
        $this->assertSame('riyadh', City::resolveFromFreeText('Riyadh - Work from home')?->code);
        $this->assertSame('jeddah', City::resolveFromFreeText('جدة - عمل عن بعد')?->code);
        $this->assertSame('dammam', City::resolveFromFreeText('Dammam (Remote)')?->code);
        $this->assertSame('khobar', City::resolveFromFreeText('الخبر - عن بعد')?->code);

        // Exact remote phrases still resolve to 'remote' via Pass 1.
        foreach (['remote', 'Work from home', 'عن بعد', 'عن بُعد', 'عمل عن بعد'] as $exactRemote) {
            $this->assertSame('remote', City::resolveFromFreeText($exactRemote)?->code, "Exact remote failed: {$exactRemote}");
        }
    }

    public function test_c4_job_news_and_backfill_preserve_multi_city_location_over_legacy_single_city(): void
    {
        $this->seed(SaudiCitySeeder::class);
        $this->resolver->flushCache();

        // 1. Create with legacy single city + richer multi-city location.
        $job = JobNews::query()->create([
            'language' => 'en',
            'title' => 'Software Engineer',
            'company' => 'Acme',
            'body' => 'Role description',
            'city' => 'riyadh',
            'location' => 'Riyadh / Jeddah',
            'is_published' => true,
            'published_at' => now(),
        ]);

        $this->assertSame('Riyadh / Jeddah', $job->city_raw);
        $this->assertSame(['riyadh', 'jeddah'], $job->city_slugs);

        // 2. Updating location does not clobber multi-city city_raw with legacy single city.
        $job->update(['location' => 'Riyadh / Jeddah / Dammam']);
        $job->refresh();
        $this->assertSame('Riyadh / Jeddah / Dammam', $job->city_raw);
        $this->assertSame(['riyadh', 'jeddah', 'dammam'], $job->city_slugs);

        // 3. Whitespace-only location falls back to city; country-only location falls back to city for slugs.
        $blankLocJob = JobNews::query()->create([
            'language' => 'en',
            'title' => 'DevOps Engineer',
            'company' => 'Acme',
            'body' => 'Role description',
            'city' => 'dammam',
            'location' => '   ',
            'is_published' => true,
            'published_at' => now(),
        ]);
        $this->assertSame('dammam', $blankLocJob->city_raw);
        $this->assertSame(['dammam'], $blankLocJob->city_slugs);

        $countryOnlyLocJob = JobNews::query()->create([
            'language' => 'en',
            'title' => 'QA Engineer',
            'company' => 'Acme',
            'body' => 'Role description',
            'city' => 'jeddah',
            'location' => 'Saudi Arabia',
            'is_published' => true,
            'published_at' => now(),
        ]);
        $this->assertSame(['jeddah'], $countryOnlyLocJob->city_slugs);

        // 4. Backfill command preserves multi-city location (both unpopulated and --force on corrupted city_raw).
        $unbackfilled = new JobNews([
            'language' => 'en',
            'title' => 'Data Analyst',
            'company' => 'Acme',
            'body' => 'Role description',
            'city' => 'riyadh',
            'location' => 'Riyadh / Jeddah',
            'is_published' => true,
            'published_at' => now(),
        ]);
        $unbackfilled->saveQuietly();

        $corrupted = new JobNews([
            'language' => 'en',
            'title' => 'Cloud Architect',
            'company' => 'Acme',
            'body' => 'Role description',
            'city' => 'riyadh',
            'city_raw' => 'riyadh',
            'city_slugs' => ['riyadh'],
            'location' => 'Riyadh / Khobar',
            'is_published' => true,
            'published_at' => now(),
        ]);
        $corrupted->saveQuietly();

        $this->artisan('cities:backfill-jobs')->assertSuccessful();
        $unbackfilled->refresh();
        $this->assertSame('Riyadh / Jeddah', $unbackfilled->city_raw);
        $this->assertSame(['riyadh', 'jeddah'], $unbackfilled->city_slugs);

        $this->artisan('cities:backfill-jobs', ['--force' => true])->assertSuccessful();
        $corrupted->refresh();
        $this->assertSame('Riyadh / Khobar', $corrupted->city_raw);
        $this->assertSame(['riyadh', 'khobar'], $corrupted->city_slugs);
    }

    public function test_c5_mobile_job_news_filters_case_insensitive_all_full_region_cities_and_remote_preset(): void
    {
        $this->seed(SaudiCitySeeder::class);
        $this->resolver->flushCache();

        $riyadhJob = JobNews::query()->create([
            'language' => 'en',
            'title' => 'Riyadh Role',
            'company' => 'Co1',
            'body' => 'Role description',
            'city' => 'riyadh',
            'location' => 'Riyadh',
            'is_remote' => false,
            'is_published' => true,
            'published_at' => now(),
        ]);

        // Seeded central city not in legacy SaudiCities::CITIES.
        $diriyahJob = JobNews::query()->create([
            'language' => 'en',
            'title' => 'Diriyah Role',
            'company' => 'Co2',
            'body' => 'Role description',
            'city' => 'diriyah',
            'location' => 'Diriyah',
            'is_remote' => false,
            'is_published' => true,
            'published_at' => now(),
        ]);

        // Multi-city job whose legacy city is western ('jeddah') but city_slugs includes central ('riyadh').
        $multiCityJob = JobNews::query()->create([
            'language' => 'en',
            'title' => 'MultiCity Jeddah+Riyadh Role',
            'company' => 'Co3',
            'body' => 'Role description',
            'city' => 'jeddah',
            'location' => 'Jeddah / Riyadh',
            'is_remote' => false,
            'is_published' => true,
            'published_at' => now(),
        ]);

        // Remote via city_slugs=['remote'] with is_remote=false.
        $remoteSlugJob = JobNews::query()->create([
            'language' => 'en',
            'title' => 'Remote Slug Role',
            'company' => 'Co4',
            'body' => 'Role description',
            'city' => 'remote',
            'location' => 'Remote',
            'is_remote' => false,
            'is_published' => true,
            'published_at' => now(),
        ]);

        // Purely western job to verify region filter excludes non-central rows.
        $jeddahOnlyJob = JobNews::query()->create([
            'language' => 'en',
            'title' => 'Jeddah Only Role',
            'company' => 'Co5',
            'body' => 'Role description',
            'city' => 'jeddah',
            'location' => 'Jeddah',
            'is_remote' => false,
            'is_published' => true,
            'published_at' => now(),
        ]);

        // (a) Case-insensitive ?city=ALL / ?city=All matches ?city=all.
        foreach (['all', 'ALL', 'All'] as $allParam) {
            $items = $this->getJson("/api/mobile/job-news?lang=en&city={$allParam}")
                ->assertOk()
                ->json('data.items');
            $this->assertCount(5, $items, "Expected all 5 jobs for city={$allParam}");
        }

        // (b) ?region=central matches Riyadh, Diriyah (seeded central city), and multi-city Jeddah+Riyadh.
        $centralIds = collect($this->getJson('/api/mobile/job-news?lang=en&region=central')->assertOk()->json('data.items'))
            ->pluck('id')
            ->all();
        $this->assertContains($riyadhJob->id, $centralIds);
        $this->assertContains($diriyahJob->id, $centralIds);
        $this->assertContains($multiCityJob->id, $centralIds);
        $this->assertNotContains($jeddahOnlyJob->id, $centralIds);
        $this->assertNotContains($remoteSlugJob->id, $centralIds);

        // (c) ?preset=remote and ?is_remote=1 both match city_slugs=['remote'] even when is_remote=false.
        foreach (['/api/mobile/job-news?lang=en&preset=remote', '/api/mobile/job-news?lang=en&is_remote=1'] as $url) {
            $remoteIds = collect($this->getJson($url)->assertOk()->json('data.items'))
                ->pluck('id')
                ->all();
            $this->assertContains($remoteSlugJob->id, $remoteIds, "Expected remoteSlugJob for {$url}");
            $this->assertNotContains($riyadhJob->id, $remoteIds, "Did not expect riyadhJob for {$url}");
        }
    }

    public function test_c7_city_inference_service_arabic_boundary_normalization_exact_labels_and_symmetric_equivalents(): void
    {
        $this->seed(SaudiCitySeeder::class);
        $this->resolver->flushCache();

        $svc = app(CityInferenceService::class);

        // (a) Non-initial ال-prefixed cities in Arabic sentences & Saudi country suffixes after ة->ه.
        $this->assertSame('riyadh', $svc->extractFromFreeText('مهندس برمجيات في الرياض'));
        $this->assertSame('medina', $svc->extractFromFreeText('خبرة خمس سنوات في المدينة المنورة، السعودية'));
        $this->assertSame('dammam', $svc->extractFromFreeText('محاسب مالي في الدمام - المملكة العربية السعودية'));

        $ref = new \ReflectionMethod(CityInferenceService::class, 'normalize');
        $ref->setAccessible(true);
        $this->assertSame('رياض', $ref->invoke($svc, 'الرياض، السعودية'));
        $this->assertSame('جده', $ref->invoke($svc, 'جدة، المملكة العربية السعودية'));
        $this->assertSame('مهندس في رياض', $ref->invoke($svc, 'مهندس في الرياض'));

        // (b) cityLabels() prefers exact slug match before falling back to equivalent slugs.
        $qassimLabels = $svc->cityLabels('qassim');
        $this->assertSame('Al-Qassim', $qassimLabels['en']);
        $this->assertSame('القصيم', $qassimLabels['ar']);

        $buraidahLabels = $svc->cityLabels('buraidah');
        $this->assertSame('Buraidah', $buraidahLabels['en']);

        // Alias not directly in cities.slug still falls back via equivalentSlugs().
        $makkahLabels = $svc->cityLabels('makkah');
        $this->assertSame('Makkah', $makkahLabels['en']);

        // (c) Symmetry & equivalence-class invariant across all EQUIVALENT_SLUGS members.
        $classes = [
            ['mecca', 'makkah'],
            ['medina', 'madinah'],
            ['ahsa', 'al-ahsa', 'al_ahsa', 'hofuf'],
            ['baha', 'al-baha', 'al_baha'],
            ['kharj', 'al-kharj', 'al_kharj'],
            ['jouf', 'al-jouf', 'al_jouf', 'sakaka'],
            ['qassim', 'buraidah'],
        ];

        foreach ($classes as $group) {
            $expectedSorted = $group;
            sort($expectedSorted);

            foreach ($group as $member) {
                $actual = $svc->equivalentSlugs($member);
                $this->assertContains($member, $actual, "Reflexivity failed for {$member}");

                $actualSorted = $actual;
                sort($actualSorted);
                $this->assertSame($expectedSorted, $actualSorted, "Equivalence class mismatch for {$member}");
            }
        }
    }
}
