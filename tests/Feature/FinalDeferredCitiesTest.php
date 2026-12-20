<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\CityController;
use App\Http\Controllers\MobileContentController;
use App\Models\City;
use App\Models\JobNews;
use App\Models\JobTitle;
use App\Services\Cities\CityResolver;
use App\Services\Notifications\CityInferenceService;
use Database\Seeders\SaudiCitySeeder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Invariant tests for deferred city/catalog fixes C35, C36, C37, C38 and the
 * backend half of W2-7-1 (live /api/cities metadata).
 */
class FinalDeferredCitiesTest extends TestCase
{
    use RefreshDatabase;

    private CityResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = app(CityResolver::class);
        $this->resolver->flushCache();
    }

    private function seededCityCollection(): Collection
    {
        return new Collection(array_map(
            static fn (array $row): City => (new City)->forceFill($row),
            SaudiCitySeeder::rows(),
        ));
    }

    // ---------------------------------------------------------------- C35

    public function test_c35_exact_only_short_names_never_match_inside_longer_phrases(): void
    {
        $cities = $this->seededCityCollection();

        foreach (['marat' => 'مرات', 'rumah' => 'رماح'] as $code => $name) {
            $this->assertContains($code, City::EXACT_ONLY_CODES);
            $this->assertSame($code, City::resolveFromFreeText($name, $cities)?->code, "exact {$name}");

            foreach (['شركة %s', '%s عديدة', 'مرتين %s الكبرى', 'Company %s Ltd'] as $template) {
                $this->assertNull(
                    City::resolveFromFreeText(sprintf($template, $name), $cities),
                    "'{$name}' embedded in a longer phrase must not resolve to {$code}",
                );
            }
        }

        // The cited review examples are just instances of the invariant above.
        $this->assertNull(City::resolveFromFreeText('مرات عديدة', $cities));
        $this->assertNull(City::resolveFromFreeText('شركة رماح', $cities));
    }

    public function test_c35_exact_only_synonyms_match_whole_field_only(): void
    {
        $cities = $this->seededCityCollection();

        $this->assertNotEmpty(City::EXACT_ONLY_SYNONYMS);
        foreach (['ليلى', 'layla', 'Layla'] as $exact) {
            $this->assertSame('aflaj', City::resolveFromFreeText($exact, $cities)?->code, $exact);
        }

        foreach (['ليلى العتيبي', 'ليلى محمد الأحمد', 'Layla Ahmed', 'Dr. Layla Al-Otaibi'] as $person) {
            $this->assertNull(City::resolveFromFreeText($person, $cities), $person);
        }

        // Non-exact-only synonyms of the same city still contain-match.
        $this->assertSame('aflaj', City::resolveFromFreeText('Riyadh Al Aflaj branch', $cities)?->code);
    }

    // ---------------------------------------------------------------- C36

    public function test_c36_hyphen_segments_resolve_by_greedy_longest_span(): void
    {
        $this->assertSame(
            ['riyadh', 'dhahran_aljanoub'],
            $this->resolver->resolve('Riyadh-Dhahran-Al-Janoub', false),
        );
        $this->assertSame(
            ['dhahran_aljanoub', 'riyadh'],
            $this->resolver->resolve('Dhahran-Al-Janoub-Riyadh', false),
        );
        $this->assertSame(['riyadh', 'jeddah'], $this->resolver->resolve('Riyadh-Jeddah', false));
        $this->assertSame(['riyadh', 'khobar'], $this->resolver->resolve('Riyadh-Al-Khobar', false));
        // Plain hyphenated names are still one place.
        $this->assertSame(['khobar'], $this->resolver->resolve('Al-Khobar, Saudi Arabia', false));
        $this->assertSame(['dhahran'], $this->resolver->resolve('Dhahran', false));
    }

    public function test_c36_negated_hyphen_segments_never_resolve_to_the_negated_place(): void
    {
        foreach (['non', 'not', 'no', 'Non', 'NOT'] as $negator) {
            foreach (['Remote', 'Riyadh', 'Jeddah'] as $place) {
                $this->assertSame([], $this->resolver->resolve("{$negator}-{$place}", false), "{$negator}-{$place}");
            }
        }

        // A negation does not swallow a neighbouring real city.
        $this->assertSame(['jeddah'], $this->resolver->resolve('Non-Remote-Jeddah', false));
        $this->assertSame(['remote'], $this->resolver->resolve('Remote', false));
    }

    public function test_c36_slash_may_be_followed_by_and_conjunctions(): void
    {
        foreach (['Riyadh / و جدة', 'Riyadh /و جدة', 'Riyadh / and Jeddah', 'Riyadh/ and Jeddah', 'Riyadh / Jeddah'] as $raw) {
            $this->assertSame(['riyadh', 'jeddah'], $this->resolver->resolve($raw, false), $raw);
        }

        // Names starting with waw are not broken by the new conjunction handling.
        $this->assertSame(['wadi_aldawasir'], $this->resolver->resolve('وادي الدواسر', false));
        $this->assertSame(['riyadh', 'wadi_aldawasir'], $this->resolver->resolve('الرياض / وادي الدواسر', false));
    }

    // ---------------------------------------------------------------- C37

    public function test_c37_location_label_prefixes_are_stripped(): void
    {
        $service = new CityInferenceService;

        foreach (['Location', 'location', 'Address', 'City', 'Based in', 'الموقع', 'المدينة'] as $label) {
            $this->assertSame('kharj', $service->extractFromFreeText("Ahmed Ali\n{$label}: Al-Kharj"), $label);
            $this->assertSame('buraidah', $service->extractFromFreeText("Ahmed Ali\n{$label}: Buraidah"), $label);
        }

        $this->assertSame('dammam', $service->extractFromFreeText("محمد\nالموقع: الدمام"));
        $this->assertSame('jeddah', $service->extractFromFreeText("Ahmed Ali\nJeddah, Saudi Arabia"));
    }

    public function test_c37_unlabelled_partial_hits_on_exact_only_names_are_skipped(): void
    {
        $service = new CityInferenceService;

        foreach (['Badr, Ahmed', 'Badr Ahmed', 'Badr / Ahmed'] as $personLine) {
            $this->assertSame('riyadh', $service->extractFromFreeText("{$personLine}\nRiyadh"), $personLine);
            $this->assertNull($service->extractFromFreeText($personLine), $personLine);
        }

        // A header line that is exactly the city (or explicitly labelled) still counts.
        $this->assertSame('badr', $service->extractFromFreeText("Ahmed\nBadr"));
        $this->assertSame('badr', $service->extractFromFreeText("Ahmed\nLocation: Badr"));
    }

    public function test_c37_remote_is_only_a_fallback(): void
    {
        $service = new CityInferenceService;

        foreach (['Onsite / Remote', 'Remote', 'Hybrid / Remote', 'Remote / Onsite'] as $workMode) {
            $this->assertSame('riyadh', $service->extractFromFreeText("Location: Riyadh\n{$workMode}"), $workMode);
            $this->assertSame('riyadh', $service->extractFromFreeText("{$workMode}\nLocation: Riyadh"), $workMode);
            $this->assertSame('remote', $service->extractFromFreeText("Ahmed Ali\n{$workMode}"), $workMode);
        }

        $this->assertSame('riyadh', $service->extractFromFreeText("Location: Riyadh, Saudi Arabia\nOnsite / Remote"));
    }

    // ---------------------------------------------------------------- C38

    public function test_c38_job_title_changes_flush_the_active_list_cache(): void
    {
        $title = JobTitle::query()->create([
            'slug' => 'first-title',
            'name_ar' => 'الأول',
            'name_en' => 'First',
            'category' => 'tech',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $slugs = fn (): array => $this->getJson('/api/mobile/job-titles')->assertOk()->json('data.*.slug');

        $this->assertSame(['first-title'], $slugs());
        $this->assertTrue(Cache::has(JobTitle::ACTIVE_CACHE_KEY));

        $second = JobTitle::query()->create([
            'slug' => 'second-title',
            'name_ar' => 'الثاني',
            'name_en' => 'Second',
            'category' => 'tech',
            'is_active' => true,
            'sort_order' => 2,
        ]);
        $this->assertFalse(Cache::has(JobTitle::ACTIVE_CACHE_KEY), 'create flushes');
        $this->assertSame(['first-title', 'second-title'], $slugs());

        $title->update(['is_active' => false]);
        $this->assertFalse(Cache::has(JobTitle::ACTIVE_CACHE_KEY), 'update flushes');
        $this->assertSame(['second-title'], $slugs());

        $second->delete();
        $this->assertFalse(Cache::has(JobTitle::ACTIVE_CACHE_KEY), 'delete flushes');
        $this->assertSame([], $slugs());
    }

    public function test_c38_city_cache_is_still_flushed_on_city_changes(): void
    {
        Cache::put(SaudiCitySeeder::CACHE_KEY, ['stale'], 60);
        Cache::put(CityController::CACHE_KEY, [['slug' => 'stale']], 60);

        City::query()->create([
            'code' => 'test_city',
            'name_ar' => 'اختبار',
            'name_en' => 'Test City',
            'is_active' => true,
        ]);

        $this->assertFalse(Cache::has(SaudiCitySeeder::CACHE_KEY));
        $this->assertFalse(Cache::has(CityController::CACHE_KEY));
    }

    private function inferCategory(string $title, ?string $body = null): string
    {
        $method = new ReflectionMethod(MobileContentController::class, 'inferJobCategory');

        return $method->invoke(
            app(MobileContentController::class),
            new JobNews(['title' => $title, 'body' => $body]),
        );
    }

    public function test_c38_infer_job_category_uses_whole_words_not_substrings(): void
    {
        // Words that merely END in short tech tokens ("it", "ui", ...) are not tech.
        foreach (['Limit Coordinator', 'Permit Clerk', 'Digit Operator', 'Deposit Officer', 'Squid Handler'] as $title) {
            $this->assertSame('general', $this->inferCategory($title), $title);
        }

        $this->assertSame('finance', $this->inferCategory('Audit Manager'));
        $this->assertSame('finance', $this->inferCategory('Credit Analyst'));
        $this->assertSame('health', $this->inferCategory('Unit Nurse'));

        // Genuine whole-word / inflected hits still classify.
        $this->assertSame('tech', $this->inferCategory('IT Support Specialist'));
        $this->assertSame('tech', $this->inferCategory('Senior Software Engineers'));
        $this->assertSame('finance', $this->inferCategory('Tax Accountants'));
        $this->assertSame('health', $this->inferCategory('Hospital Pharmacist Assistant'));
    }

    public function test_c38_infer_job_category_understands_arabic_keywords(): void
    {
        $this->assertSame('tech', $this->inferCategory('مهندس برمجيات'));
        $this->assertSame('tech', $this->inferCategory('مطور تطبيقات'));
        $this->assertSame('tech', $this->inferCategory('مهندس بيانات'));
        $this->assertSame('finance', $this->inferCategory('محاسب أول'));
        $this->assertSame('finance', $this->inferCategory('مدقق مالي'));
        $this->assertSame('health', $this->inferCategory('ممرضة عناية مركزة'));
        $this->assertSame('health', $this->inferCategory('طبيب عام'));
        $this->assertSame('health', $this->inferCategory('أخصائي في المستشفى'));
        $this->assertSame('general', $this->inferCategory('سائق توصيل'));
    }

    // ------------------------------------------------------------- W2-7-1

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function assertCatalogCarriesFlutterMetadata(array $rows): void
    {
        $this->assertNotEmpty($rows);

        foreach ($rows as $row) {
            foreach (['slug', 'name_ar', 'name_en', 'region_slug', 'metro_slug', 'province_ar', 'province_en', 'synonyms', 'aliases', 'sort_weight'] as $key) {
                $this->assertArrayHasKey($key, $row, "{$row['slug']} missing {$key}");
            }
            $this->assertIsArray($row['synonyms']);
            $this->assertIsArray($row['aliases']);
            $this->assertNotEmpty($row['synonyms'], "{$row['slug']} has no synonyms");
            foreach (array_merge($row['synonyms'], $row['aliases']) as $s) {
                $this->assertIsString($s);
                $this->assertNotSame('', trim($s));
            }
        }

        $bySlug = [];
        foreach ($rows as $row) {
            $bySlug[$row['slug']] = $row;
        }

        $this->assertContains('hofuf', $bySlug['ahsa']['synonyms']);
        $this->assertContains('الهفوف', $bySlug['ahsa']['synonyms']);
        $this->assertContains('jiddah', $bySlug['jeddah']['synonyms']);
        $this->assertContains('work from home', $bySlug['remote']['synonyms']);
        $this->assertSame('Riyadh Province', $bySlug['riyadh']['province_en']);
        $this->assertSame('منطقة الرياض', $bySlug['riyadh']['province_ar']);
    }

    public function test_w2_7_1_api_cities_emits_metadata_from_the_database(): void
    {
        $this->seed(SaudiCitySeeder::class);
        Cache::forget(CityController::CACHE_KEY);

        $rows = $this->getJson('/api/cities')->assertOk()->json('data');
        $this->assertCatalogCarriesFlutterMetadata($rows);

        // Second hit is served from cache with the same shape.
        $this->assertCatalogCarriesFlutterMetadata($this->getJson('/api/cities')->assertOk()->json('data'));
    }

    public function test_w2_7_1_api_cities_emits_metadata_from_the_seeder_fallback(): void
    {
        $this->assertSame(0, City::query()->count());
        Cache::forget(CityController::CACHE_KEY);

        $this->assertCatalogCarriesFlutterMetadata($this->getJson('/api/cities')->assertOk()->json('data'));
    }

    public function test_w2_7_1_stale_cached_payloads_without_metadata_are_rebuilt(): void
    {
        $this->seed(SaudiCitySeeder::class);
        Cache::put(CityController::CACHE_KEY, [['slug' => 'riyadh', 'name_ar' => 'x', 'name_en' => 'x']], 3600);

        $rows = $this->getJson('/api/cities')->assertOk()->json('data');

        $this->assertGreaterThan(1, count($rows));
        $this->assertCatalogCarriesFlutterMetadata($rows);
    }
}
