<?php

namespace Tests\Feature;

use App\Enums\AiStatus;
use App\Models\CvAnalysis;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Services\Ats\CareerPivotDetector;
use App\Services\AtsScoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CareerPivotAndComparisonTest extends TestCase
{
    use RefreshDatabase;

    public function test_source_analysis_id_migration_is_idempotent(): void
    {
        $this->assertTrue(Schema::hasColumn('generated_cvs', 'source_analysis_id'));

        $migration = require database_path('migrations/2026_12_12_000002_add_source_analysis_id_to_generated_cvs.php');
        $migration->up();

        $this->assertTrue(Schema::hasColumn('generated_cvs', 'source_analysis_id'));
    }

    public function test_career_pivot_detector_identifies_cross_domain_pivots_and_transferable_keywords(): void
    {
        $ecommerceToPharmacyCv = <<<'CV'
Noura Al-Qahtani
Pharmacist
noura@example.com | +966 55 123 4567

Professional Summary
Pharmacy graduate with hands-on operations, inventory, documentation, and compliance experience in fast-paced retail environments.

Experience
E-commerce Specialist, Gulf Marketplace, 2021 - 2025
- Managed Shopify product listings, inventory tracking, and quality reporting across 1,200 SKUs.
- Coordinated customer communication and compliance documentation with regional suppliers.

Education
Bachelor of Pharmacy (PharmD), King Saud University, 2020
CV;

        $pivot = CareerPivotDetector::detect($ecommerceToPharmacyCv, 'Clinical Pharmacist');

        $this->assertTrue($pivot['is_pivot']);
        $this->assertSame('ecommerce', $pivot['source_category']);
        $this->assertSame('pharmacy', $pivot['target_category']);
        $this->assertNotEmpty($pivot['source_label_ar']);
        $this->assertNotEmpty($pivot['source_label_en']);
        $this->assertNotEmpty($pivot['target_label_ar']);
        $this->assertNotEmpty($pivot['target_label_en']);
        $this->assertNotEmpty($pivot['transferable_keywords']);
        $this->assertLessThanOrEqual(6, count($pivot['transferable_keywords']));
        // Grounded target/general keywords from the CV should be surfaced
        $this->assertContains('inventory', $pivot['transferable_keywords']);

        // Arabic cross-domain pivot (marketing -> engineering)
        $arabicPivotCv = <<<'CV'
خالد الحربي
أخصائي تسويق رقمي
khalid@example.com | +966501112233

الخبرة العملية
أخصائي تسويق رقمي، شركة آفاق، 2021 - 2025
- أدرت حملات التسويق والتنسيق وإعداد التقارير والجودة.

التعليم
بكالوريوس هندسة مدنية، 2020
CV;

        $arPivot = CareerPivotDetector::detect($arabicPivotCv, 'مهندس موقع مدني');
        $this->assertTrue($arPivot['is_pivot']);
        $this->assertSame('marketing', $arPivot['source_category']);
        $this->assertSame('engineering', $arPivot['target_category']);
        $this->assertNotEmpty($arPivot['transferable_keywords']);
        $this->assertLessThanOrEqual(6, count($arPivot['transferable_keywords']));
    }

    public function test_career_pivot_detector_returns_false_for_same_domain_and_general_roles(): void
    {
        $sameDomainCv = <<<'CV'
Salem Sayer
Laravel Developer
salem@example.com | +966591890300

Experience
Laravel Backend Developer, Sirati Labs, 2021 - 2025
- Developed REST APIs and SQL pipelines in PHP and Laravel.
CV;

        $same = CareerPivotDetector::detect($sameDomainCv, 'Senior Backend Developer');
        $this->assertFalse($same['is_pivot']);
        $this->assertSame('software', $same['source_category']);
        $this->assertSame('software', $same['target_category']);
        $this->assertSame([], $same['transferable_keywords']);

        // Unknown / general target role -> is_pivot must be false
        $generalTarget = CareerPivotDetector::detect($sameDomainCv, 'General Coordinator');
        $this->assertFalse($generalTarget['is_pivot']);
        $this->assertSame('general', $generalTarget['target_category']);
        $this->assertSame([], $generalTarget['transferable_keywords']);

        // Unknown / general source role -> is_pivot must be false
        $generalSourceCv = <<<'CV'
Ali Test
General Associate
ali@example.com

Experience
General Associate, Local Co, 2022 - 2025
- Handled daily coordination and filing tasks.
CV;
        $generalSource = CareerPivotDetector::detect($generalSourceCv, 'Laravel Backend Developer');
        $this->assertFalse($generalSource['is_pivot']);
        $this->assertSame('general', $generalSource['source_category']);
        $this->assertSame([], $generalSource['transferable_keywords']);

        // Explicit valid targetCategoryHint overrides free-text target inference
        $hinted = CareerPivotDetector::detect($sameDomainCv, 'General Role', 'finance');
        $this->assertTrue($hinted['is_pivot']);
        $this->assertSame('software', $hinted['source_category']);
        $this->assertSame('finance', $hinted['target_category']);
    }

    public function test_transferable_keywords_only_include_evidenced_cross_domain_overlap(): void
    {
        // Software (React/TypeScript only, no python/sql) -> Data Analyst
        $reactCv = <<<'CV'
Lina Al-Harbi
Frontend Developer
lina@example.com | +966551234567

Experience
Frontend Developer, Pixel Labs, 2021 - 2025
- Built React and TypeScript web applications with strong communication and documentation.
CV;

        $pivot = CareerPivotDetector::detect($reactCv, 'Data Analyst');
        $this->assertTrue($pivot['is_pivot']);
        $this->assertSame('software', $pivot['source_category']);
        $this->assertSame('data', $pivot['target_category']);
        $this->assertNotContains('python', $pivot['transferable_keywords']);
        $this->assertNotContains('sql', $pivot['transferable_keywords']);

        // When SQL IS evidenced in the CV (but Python is not), SQL is included and Python is excluded
        $sqlCv = $reactCv."\n- Wrote PostgreSQL and SQL reporting views for product managers.";
        $sqlPivot = CareerPivotDetector::detect($sqlCv, 'Data Analyst');
        $this->assertContains('sql', $sqlPivot['transferable_keywords']);
        $this->assertNotContains('python', $sqlPivot['transferable_keywords']);
    }

    public function test_domain_managers_do_not_trigger_false_career_pivot(): void
    {
        $pairs = [
            ['Sales Manager', 'Sales Representative', 'sales'],
            ['Finance Director', 'Senior Accountant', 'finance'],
            ['HR Manager', 'Talent Acquisition Specialist', 'hr'],
        ];

        foreach ($pairs as [$sourceRole, $targetRole, $expectedCategory]) {
            $cv = <<<CV
Candidate Name
{$sourceRole}
candidate@example.com

Experience
{$sourceRole}, Acme Corp, 2020 - 2025
- Delivered measurable outcomes across regional operations.
CV;

            $pivot = CareerPivotDetector::detect($cv, $targetRole);
            $this->assertFalse($pivot['is_pivot'], "{$sourceRole} -> {$targetRole} must not be flagged as a career pivot.");
            $this->assertSame($expectedCategory, $pivot['source_category']);
            $this->assertSame($expectedCategory, $pivot['target_category']);
        }
    }

    public function test_generated_cv_resource_includes_score_comparison_only_when_scorer_version_matches(): void
    {
        $user = User::factory()->create();

        $beforeCriteria = $this->criteriaFixture([
            'format' => 10,
            'keywords' => 14,
            'structure' => 11,
            'experience' => 9,
            'education' => 6,
            'summary' => 3,
            'contact' => 2,
        ]);

        $afterCriteria = $this->criteriaFixture([
            'format' => 14,
            'keywords' => 24,
            'structure' => 14,
            'experience' => 17,
            'education' => 8,
            'summary' => 5,
            'contact' => 5,
        ]);

        $analysis = CvAnalysis::create([
            'user_id' => $user->id,
            'target_job_title' => 'Laravel Backend Developer',
            'input_method' => 'text',
            'resume_text' => 'Original resume text',
            'score_total' => 55,
            'grade' => 'D',
            'scorer_version' => AtsScoringService::SCORER_VERSION,
            'category' => 'software',
            'criteria' => $beforeCriteria,
            'strengths' => [],
            'weaknesses' => [],
            'keywords_found' => [],
            'keywords_missing' => [],
            'quick_wins' => [],
            'ai_status' => AiStatus::Completed,
        ]);

        // 1. Matching scorer_version -> score_comparison populated with accurate deltas
        $matchingCv = $this->createGeneratedCv($user, [
            'source_analysis_id' => $analysis->id,
            'score_total' => 87,
            'grade' => 'A',
            'scorer_version' => AtsScoringService::SCORER_VERSION,
            'criteria' => $afterCriteria,
        ]);

        $matchingResponse = $this->actingAs($user, 'sanctum')
            ->getJson("/api/generated-cvs/{$matchingCv->id}");

        $matchingResponse->assertOk()
            ->assertJsonPath('data.scorer_version', AtsScoringService::SCORER_VERSION)
            ->assertJsonPath('data.source_analysis_id', $analysis->id)
            ->assertJsonPath('data.score_comparison.before_score', 55)
            ->assertJsonPath('data.score_comparison.after_score', 87)
            ->assertJsonPath('data.score_comparison.delta', 32)
            ->assertJsonPath('data.score_comparison.before_grade', 'D')
            ->assertJsonPath('data.score_comparison.after_grade', 'A')
            ->assertJsonPath('data.score_comparison.scorer_version', AtsScoringService::SCORER_VERSION);

        $criteriaDeltas = $matchingResponse->json('data.score_comparison.criteria_deltas');
        $this->assertCount(count(AtsScoringService::CRITERIA_META), $criteriaDeltas);
        $keywordsDelta = collect($criteriaDeltas)->firstWhere('key', 'keywords');
        $this->assertSame(14, $keywordsDelta['before']);
        $this->assertSame(24, $keywordsDelta['after']);
        $this->assertSame(10, $keywordsDelta['delta']);
        $this->assertSame(30, $keywordsDelta['max']);

        // 2. Mismatched scorer_version -> score_comparison MUST be strictly null
        $mismatchedCv = $this->createGeneratedCv($user, [
            'source_analysis_id' => $analysis->id,
            'score_total' => 87,
            'grade' => 'A',
            'scorer_version' => '1.0',
            'criteria' => $afterCriteria,
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/generated-cvs/{$mismatchedCv->id}")
            ->assertOk()
            ->assertJsonPath('data.source_analysis_id', $analysis->id)
            ->assertJsonPath('data.scorer_version', '1.0')
            ->assertJsonPath('data.score_comparison', null);

        // 3. Null scorer_version -> score_comparison MUST be strictly null
        $nullVersionCv = $this->createGeneratedCv($user, [
            'source_analysis_id' => $analysis->id,
            'score_total' => 87,
            'grade' => 'A',
            'scorer_version' => null,
            'criteria' => $afterCriteria,
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/generated-cvs/{$nullVersionCv->id}")
            ->assertOk()
            ->assertJsonPath('data.score_comparison', null);

        // 4. Null source_analysis_id -> score_comparison MUST be strictly null
        $standaloneCv = $this->createGeneratedCv($user, [
            'source_analysis_id' => null,
            'score_total' => 87,
            'grade' => 'A',
            'scorer_version' => AtsScoringService::SCORER_VERSION,
            'criteria' => $afterCriteria,
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/generated-cvs/{$standaloneCv->id}")
            ->assertOk()
            ->assertJsonPath('data.source_analysis_id', null)
            ->assertJsonPath('data.score_comparison', null);
    }

    /**
     * @param  array<string, int>  $scores
     * @return array<string, array{key: string, score: int, max: int, label: string}>
     */
    private function criteriaFixture(array $scores): array
    {
        $criteria = [];
        foreach (AtsScoringService::CRITERIA_META as $key => $meta) {
            $criteria[$key] = [
                'key' => $key,
                'score' => $scores[$key] ?? 0,
                'max' => $meta['max'],
                'label' => $meta['label'],
            ];
        }

        return $criteria;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createGeneratedCv(User $user, array $overrides = []): GeneratedCv
    {
        return GeneratedCv::create(array_merge([
            'user_id' => $user->id,
            'full_name' => 'Test Candidate',
            'email' => 'candidate@example.com',
            'phone' => '+966 55 123 4567',
            'linkedin' => 'linkedin.com/in/candidate',
            'location' => 'Riyadh',
            'target_job_title' => 'Laravel Backend Developer',
            'language' => 'en',
            'summary_input' => 'Backend developer.',
            'skills_input' => 'PHP, Laravel',
            'experience_input' => 'Backend developer at TechCo 2021 - 2025.',
            'education_input' => 'BSc Computer Science 2020',
            'generated_markdown' => "## Summary\nBackend developer.",
            'form_payload' => [],
            'ai_status' => AiStatus::Completed,
            'score_total' => 80,
            'grade' => 'A',
            'scorer_version' => AtsScoringService::SCORER_VERSION,
            'criteria' => [],
        ], $overrides));
    }
}
