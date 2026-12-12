<?php

namespace Tests\Feature;

use App\Enums\AiStatus;
use App\Models\CvAnalysis;
use App\Models\User;
use App\Services\Ats\EnhancementGapsBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EnhancementGapsTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_and_non_owner_requests_are_rejected(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $analysis = $this->createAnalysis($owner, 'Backend Engineer', 'Minimal CV without dates or links.', 42, ['Laravel', 'SQL']);

        $this->getJson("/api/analyses/{$analysis->id}/enhancement-gaps")
            ->assertUnauthorized();

        Sanctum::actingAs($other);

        $this->getJson("/api/analyses/{$analysis->id}/enhancement-gaps")
            ->assertNotFound();

        $this->getJson("/api/cv-analyses/{$analysis->id}/enhancement-gaps")
            ->assertNotFound();
    }

    public function test_returns_dynamic_gaps_capped_at_five_sorted_by_estimated_points_desc(): void
    {
        $owner = User::factory()->create();
        Sanctum::actingAs($owner);

        $resumeText = <<<'CV'
Salem Al-Qahtani
salem@example.com | +966501234567

Summary
Backend engineer building web applications and internal dashboards.

Experience
Software Engineer at Riyadh Tech
- Built backend APIs and integrated internal reporting tools for operations teams.
- Maintained database schemas and supported daily deployments across environments.
- Coordinated feature delivery with product designers and QA engineers.

Education
Bachelor of Computer Science
CV;

        $missingKeywords = [
            'Laravel', 'Docker', 'Redis', 'Kubernetes', 'CI/CD',
            'PostgreSQL', 'GraphQL', 'Microservices', 'Terraform', 'AWS',
        ];

        $analysis = $this->createAnalysis($owner, 'Senior Backend Engineer', $resumeText, 52, $missingKeywords);

        foreach (["/api/analyses/{$analysis->id}/enhancement-gaps", "/api/cv-analyses/{$analysis->id}/enhancement-gaps"] as $url) {
            $response = $this->getJson($url)->assertOk();
            $data = $response->json('data');

            $this->assertSame($analysis->id, $data['analysis_id']);
            $this->assertSame(52, $data['current_score']);
            $this->assertGreaterThanOrEqual($data['current_score'], $data['skip_ceiling_score']);
            $this->assertGreaterThanOrEqual($data['skip_ceiling_score'], $data['estimated_max_score']);
            $this->assertLessThanOrEqual(100, $data['estimated_max_score']);

            $gaps = $data['gaps'];
            $this->assertIsArray($gaps);
            $this->assertNotEmpty($gaps);
            $this->assertLessThanOrEqual(EnhancementGapsBuilder::MAX_GAPS, count($gaps));

            $prevPoints = PHP_INT_MAX;
            $types = [];
            foreach ($gaps as $gap) {
                $this->assertSame([
                    'id',
                    'type',
                    'title_ar',
                    'title_en',
                    'hint_ar',
                    'hint_en',
                    'estimated_points',
                    'required',
                    'context',
                    'options',
                ], array_keys($gap));
                $this->assertFalse($gap['required']);
                $this->assertLessThanOrEqual($prevPoints, $gap['estimated_points']);
                $prevPoints = $gap['estimated_points'];
                $types[] = $gap['type'];

                if ($gap['type'] === 'keywords_confirm') {
                    $this->assertLessThanOrEqual(EnhancementGapsBuilder::MAX_KEYWORD_OPTIONS, count($gap['options']));
                    $this->assertNotEmpty($gap['options']);
                } else {
                    $this->assertSame([], $gap['options']);
                }

                if ($gap['type'] === 'metric_bullet') {
                    $this->assertNotNull($gap['context']);
                }
            }

            $this->assertContains('keywords_confirm', $types);
            $this->assertContains('metric_bullet', $types);
            $this->assertContains('missing_dates', $types);
            $this->assertContains('contact_linkedin', $types);
        }
    }

    public function test_complete_cv_with_metrics_dates_linkedin_and_no_missing_keywords_returns_empty_gaps(): void
    {
        $owner = User::factory()->create();
        Sanctum::actingAs($owner);

        $completeCv = <<<'CV'
Noura Al-Otaibi
noura@example.com | +966551112222 | linkedin.com/in/noura-otaibi

Summary
Senior Data Engineer with 6 years of experience delivering analytics platforms.

Experience
Senior Data Engineer | FinTech Co | 2021 - 2025
- Reduced ETL pipeline latency by 45% across 120 daily jobs.
- Built SQL warehouses serving 300+ internal analysts.
- حسّنت دقة التقارير بنسبة ٣٥٪ وخفضت التكلفة 200,000 SAR.

Education
BSc Computer Science | King Saud University | 2019
CV;

        $analysis = $this->createAnalysis($owner, 'Senior Data Engineer', $completeCv, 89, []);

        $data = $this->getJson("/api/analyses/{$analysis->id}/enhancement-gaps")
            ->assertOk()
            ->json('data');

        $this->assertSame([], $data['gaps']);
        $this->assertSame(89, $data['current_score']);
        $this->assertGreaterThanOrEqual(89, $data['skip_ceiling_score']);
        $this->assertLessThanOrEqual(100, $data['estimated_max_score']);
        $this->assertGreaterThanOrEqual($data['skip_ceiling_score'], $data['estimated_max_score']);
        $this->assertIsArray($data['career_pivot']);
        $this->assertFalse($data['career_pivot']['is_pivot']);
    }

    public function test_career_pivot_cv_includes_career_pivot_metadata_and_confirm_gap_within_five_cap(): void
    {
        $owner = User::factory()->create();
        Sanctum::actingAs($owner);

        $pivotResume = <<<'CV'
Huda Al-Zahrani
huda@example.com | +966501112233

Summary
E-commerce Specialist managing Shopify stores, catalog operations, and online conversion campaigns.

Experience
E-commerce Specialist | Gulf Retail
- Managed product listings and checkout conversion workflows.
- Coordinated inventory tracking and vendor operations.

Education
Bachelor of Pharmacy
CV;

        $analysis = $this->createAnalysis(
            $owner,
            'Clinical Pharmacist',
            $pivotResume,
            48,
            ['Dispensing', 'Clinical Pharmacy', 'Patient Counseling', 'SFDA'],
        );

        $data = $this->getJson("/api/cv-analyses/{$analysis->id}/enhancement-gaps")
            ->assertOk()
            ->json('data');

        $pivot = $data['career_pivot'];
        $this->assertTrue($pivot['is_pivot']);
        $this->assertSame('ecommerce', $pivot['source_category']);
        $this->assertNotSame('ecommerce', $pivot['target_category']);
        $this->assertNotSame('general', $pivot['target_category']);

        $gaps = $data['gaps'];
        $this->assertLessThanOrEqual(EnhancementGapsBuilder::MAX_GAPS, count($gaps));

        $pivotGap = collect($gaps)->firstWhere('type', 'career_pivot_confirm');
        $this->assertNotNull($pivotGap, 'Pivot CV must include career_pivot_confirm gap item.');
        $this->assertSame('career_pivot.confirm', $pivotGap['id']);
        $this->assertSame(5, $pivotGap['estimated_points']);
        $this->assertFalse($pivotGap['required']);
        $this->assertSame(
            "{$pivot['source_label_en']} -> {$pivot['target_label_en']}",
            $pivotGap['context'],
        );
        $this->assertSame($pivot['transferable_keywords'], $pivotGap['options']);
    }

    public function test_score_bounds_invariant_holds_across_full_score_range(): void
    {
        $owner = User::factory()->create();
        $builder = new EnhancementGapsBuilder;

        foreach ([0, 25, 50, 74, 88, 96, 100] as $scoreTotal) {
            $analysis = $this->createAnalysis(
                $owner,
                'Product Manager',
                "Candidate\nSummary\nProduct manager.\nExperience\nPM\n- Managed backlog items across squads.",
                $scoreTotal,
                ['Roadmap', 'KPI', 'Agile'],
            );

            $result = $builder->build($analysis);

            $this->assertGreaterThanOrEqual(0, $result['current_score']);
            $this->assertLessThanOrEqual($result['skip_ceiling_score'], $result['current_score']);
            $this->assertLessThanOrEqual($result['estimated_max_score'], $result['skip_ceiling_score']);
            $this->assertLessThanOrEqual(100, $result['estimated_max_score']);
            $this->assertLessThanOrEqual(EnhancementGapsBuilder::MAX_GAPS, count($result['gaps']));
        }
    }

    public function test_quantified_metrics_recognize_plus_suffix_and_arabic_tanwin_and_plural_units(): void
    {
        $owner = User::factory()->create();
        $builder = new EnhancementGapsBuilder;

        $quantifiedCv = <<<'CV'
سارة الحربي
sara@example.com | +966501112233 | linkedin.com/in/sara-harbi

## Summary
5+ years of experience leading regional customer operations.

## Experience
### Operations Lead | Gulf Corp | 2021 - Present
- خدمت 150 عميلاً شهرياً مع الالتزام باتفاقيات مستوى الخدمة.
- أنجزت 12 مشروعاً في التحول الرقمي خلال 3 سنوات.
- قدت 8 مشاريع بالتعاون مع 20 موظفين في الفروع.

## Education
بكالوريوس إدارة أعمال، 2019
CV;

        $analysis = $this->createAnalysis($owner, 'Operations Lead', $quantifiedCv, 85, []);
        $result = $builder->build($analysis);

        $types = array_column($result['gaps'], 'type');
        $this->assertNotContains('metric_bullet', $types, 'CV with 5+, عميلاً, مشروعاً, مشاريع, موظفين, سنوات must not emit metric_bullet gaps.');
        $this->assertNotContains('missing_dates', $types);
        $this->assertNotContains('contact_linkedin', $types);
    }

    public function test_h3_subheadings_under_h2_experience_are_preserved_for_bullets_and_role_context(): void
    {
        $owner = User::factory()->create();
        $builder = new EnhancementGapsBuilder;

        $h3Cv = <<<'CV'
# Rami Al-Qahtani
rami@example.com | +966551234567 | linkedin.com/in/rami-qahtani

## Summary
- Passionate engineer focused on distributed systems and clean architecture.

## Experience
### Senior Backend Engineer | Acme Corp
- Built internal billing services and coordinated weekly release cycles.
- Maintained database migrations across staging and production clusters.

## Education
### B.Sc. Computer Science | King Saud University
CV;

        $analysis = $this->createAnalysis($owner, 'Senior Backend Engineer', $h3Cv, 60, []);
        $result = $builder->build($analysis);

        $metricGaps = array_values(array_filter(
            $result['gaps'],
            static fn (array $g): bool => $g['type'] === 'metric_bullet',
        ));
        $this->assertNotEmpty($metricGaps);
        foreach ($metricGaps as $gap) {
            $this->assertStringNotContainsString('Passionate engineer', (string) $gap['context']);
        }
        $this->assertSame(
            'Built internal billing services and coordinated weekly release cycles.',
            $metricGaps[0]['context'],
        );

        $datesGap = collect($result['gaps'])->firstWhere('type', 'missing_dates');
        $this->assertNotNull($datesGap);
        $this->assertSame('Senior Backend Engineer | Acme Corp', $datesGap['context']);
    }

    public function test_linkedin_gap_requires_profile_url_and_present_date_ranges_satisfy_dates(): void
    {
        $owner = User::factory()->create();
        $builder = new EnhancementGapsBuilder;

        // 1. Mentioning "LinkedIn Ads" without a profile URL must still emit contact_linkedin
        $linkedinMentionCv = <<<'CV'
Maha Al-Harbi
maha@example.com | +966551234567

## Experience
### Marketing Specialist | Horizon Co | 2021 - Present
- Managed LinkedIn Ads campaigns increasing qualified leads by 40% across 12 clients.
- Delivered 30% lower CPA across 50+ regional campaigns.
- Grew organic reach by 60% over 12 months.
CV;

        $analysis = $this->createAnalysis($owner, 'Marketing Specialist', $linkedinMentionCv, 78, []);
        $result = $builder->build($analysis);
        $types = array_column($result['gaps'], 'type');

        $this->assertContains('contact_linkedin', $types, 'Bare mention of LinkedIn Ads must not suppress contact_linkedin gap.');
        $this->assertNotContains('missing_dates', $types, '2021 - Present must satisfy experience dates.');

        // 2. Arabic present ranges (حتى الآن / الآن) also satisfy experience dates
        foreach (['2021 – حتى الآن', '2022 - الآن', '2020 - Current', '2023 - Now'] as $presentRange) {
            $cv = "أحمد\nahmed@example.com | linkedin.com/in/ahmed\n\n## الخبرات العملية\nمهندس | شركة | {$presentRange}\n- رفعت الأداء 30% وخفضت التكلفة 20% وأنجزت 10 مشاريع.";
            $res = $builder->build($this->createAnalysis($owner, 'مهندس برمجيات', $cv, 80, []));
            $this->assertNotContains(
                'missing_dates',
                array_column($res['gaps'], 'type'),
                "Range '{$presentRange}' must not be flagged as missing_dates.",
            );
        }

        // 3. Single bare year without a range must still emit missing_dates
        $singleYearCv = "Ali\nali@example.com | linkedin.com/in/ali\n\n## Experience\nEngineer | Co | 2021\n- Improved speed by 30%, reduced cost by 20%, served 50 clients.";
        $singleYearRes = $builder->build($this->createAnalysis($owner, 'Engineer', $singleYearCv, 75, []));
        $this->assertContains('missing_dates', array_column($singleYearRes['gaps'], 'type'));
    }

    /**
     * @param  list<string>  $keywordsMissing
     */
    private function createAnalysis(
        User $user,
        string $targetJobTitle,
        string $resumeText,
        int $scoreTotal,
        array $keywordsMissing,
    ): CvAnalysis {
        return CvAnalysis::create([
            'user_id' => $user->id,
            'target_job_title' => $targetJobTitle,
            'input_method' => 'paste',
            'resume_text' => $resumeText,
            'score_total' => $scoreTotal,
            'grade' => $scoreTotal >= 85 ? 'A' : ($scoreTotal >= 70 ? 'B' : 'C'),
            'criteria' => [],
            'strengths' => [],
            'weaknesses' => [],
            'keywords_found' => [],
            'keywords_missing' => $keywordsMissing,
            'quick_wins' => [],
            'ai_status' => AiStatus::Completed,
        ]);
    }
}
