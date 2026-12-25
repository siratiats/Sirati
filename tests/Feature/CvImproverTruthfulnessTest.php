<?php

namespace Tests\Feature;

use App\Http\Controllers\GeneratedCvController;
use App\Models\CvAnalysis;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Services\Ats\EnhancementGapsBuilder;
use App\Services\CvImprover\CvImproverSuggestionService;
use App\Support\CvSourceText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/** Improving a CV must keep the jobs, the name and the size of every claim. */
class CvImproverTruthfulnessTest extends TestCase
{
    use RefreshDatabase;

    private function rewrite(string $bullet, bool $isAr): string
    {
        return (new ReflectionMethod(CvImproverSuggestionService::class, 'strengthenBulletActionVerb'))
            ->invoke(app(CvImproverSuggestionService::class), $bullet, $isAr);
    }

    private function arabicCv(string $heading): string
    {
        return "السيرة الذاتية\nسالم أحمد\nمحاسب أول\nsalem@example.com | +966591890300\n\nالملخص المهني\nمحاسب بخبرة خمس سنوات في الشركات المتوسطة.\n\n{$heading}\nمحاسب أول | شركة النور | 2020 – 2024\n- مسؤول عن إعداد الميزانية السنوية للشركة\n- المساعدة في إغلاق الحسابات الشهرية\n\nالتعليم\nبكالوريوس محاسبة | جامعة الملك سعود\n\nالمهارات\nالمحاسبة، التدقيق";
    }

    #[DataProvider('experienceHeadingProvider')]
    public function test_the_improved_cv_keeps_its_jobs_under_any_experience_heading(string $heading): void
    {
        Sanctum::actingAs(User::factory()->create());
        $session = $this->postJson('/api/cv-improver/sessions', ['resume_text' => $this->arabicCv($heading), 'language' => 'ar'])->assertCreated();
        $session->assertJsonPath('data.extracted_contact.full_name', 'سالم أحمد')->assertJsonPath('data.target_job_title', 'محاسب أول');

        $keys = collect($session->json('data.suggestions'))->reject(fn (array $s): bool => $s['requires_fact_confirmation'])->pluck('key')->all();
        $this->assertContains('summary_strengthen', $keys);
        $this->assertContains('exp_action_verb_1', $keys);

        $applied = $this->postJson("/api/cv-improver/sessions/{$session->json('data.analysis_id')}/apply", ['suggestion_keys' => $keys, 'language' => 'ar'])->assertSuccessful();
        $document = GeneratedCv::findOrFail($applied->json('data.generated_cv.id'))->cvDocument();

        $this->assertSame('سالم أحمد', $document->personal->fullName->ar);
        $this->assertCount(1, $document->experience);
        $this->assertSame('شركة النور', $document->experience[0]->company->ar);
        $this->assertSame(['أعددت الميزانية السنوية للشركة', 'ساعدت في إغلاق الحسابات الشهرية'], array_map(fn ($b) => $b->ar, $document->experience[0]->bullets));
        $this->assertStringNotContainsString('شركة النور', $document->summary->ar);
    }

    public static function experienceHeadingProvider(): array
    {
        $headings = ['الخبرة العملية', 'الخبرة', 'خبراتي العملية', 'الخبرات', 'الخبره المهنيه', 'المسيرة المهنية', '**الخبرة العملية**', 'الخبرة العملية:', '## الخبرة العملية', 'Relevant Experience'];

        return array_combine($headings, array_map(static fn (string $h): array => [$h], $headings));
    }

    #[DataProvider('experienceHeadingProvider')]
    public function test_every_reader_ends_the_previous_section_at_the_experience_heading(string $heading): void
    {
        $heading = trim($heading, '*'); // only the improver reads bold headings
        $cv = "التعليم\nبكالوريوس محاسبة\n\n{$heading}\nمحاسب | شركة النور\n- أعددت الميزانية السنوية\n";

        $education = (new ReflectionMethod(GeneratedCvController::class, 'extractHeadingSection'))
            ->invoke(app(GeneratedCvController::class), $cv, '/^(?:#{1,3}\s*)?التعليم\s*:?$/u');
        $this->assertSame('بكالوريوس محاسبة', $education);

        $lines = (new ReflectionMethod(EnhancementGapsBuilder::class, 'extractExperienceSectionLines'))->invoke(new EnhancementGapsBuilder, $cv);
        $this->assertSame(['محاسب | شركة النور', '- أعددت الميزانية السنوية'], $lines);
    }

    public function test_volunteering_and_role_lines_are_not_work_history_headings(): void
    {
        foreach (['Volunteer Experience', 'الخبرات التطوعية', 'Technical Lead', 'Career Objective', 'Skills', 'مشرف خبرات'] as $line) {
            $this->assertSame($line, CvSourceText::canonicalHeading($line));
        }
    }

    // ── Names ───────────────────────────────────────────────────────────────────

    #[DataProvider('nameProvider')]
    public function test_the_name_is_read_past_titles_labels_and_contact_lines(?string $expected, string $text): void
    {
        $this->assertSame($expected, CvSourceText::candidateName($text));

        $user = (string) (new ReflectionMethod(GeneratedCvController::class, 'guessFullName'))->invoke(app(GeneratedCvController::class), $text, 'Account Name');
        $contact = app(CvImproverSuggestionService::class)->extractContact($text, 'Account Name');
        $this->assertSame($expected ?? 'Account Name', $user);
        $this->assertSame($expected ?? 'Account Name', $contact['full_name']);
    }

    public static function nameProvider(): array
    {
        $cases = [];
        foreach (['Curriculum Vitae', 'CURRICULUM VITAE', 'CV', 'C.V.', 'Resume', 'Résumé', 'My CV', 'السيرة الذاتية', 'سيرة ذاتية', 'السيره الذاتيه', '# Curriculum Vitae', '**Resume**', 'Personal Information', 'البيانات الشخصية', 'sara@example.com', '+966 50 111 2233'] as $lead) {
            $cases["after {$lead}"] = ['Sara Ali', "{$lead}\n\nSara Ali\nAccountant"];
            $cases["only {$lead}"] = [null, "{$lead}\n\nSummary\nAccountant with five years."];
        }

        return $cases + [
            'title and name on one line' => ['Sara Ali', "Curriculum Vitae - Sara Ali\nAccountant"],
            'cv of' => ['Sara Ali', "CV of Sara Ali\nAccountant"],
            'arabic same line' => ['سارة علي', "السيرة الذاتية: سارة علي\nمحاسبة"],
            'labelled' => ['سارة علي', "الاسم: سارة علي\nمحاسبة"],
            'initials are not a title' => ['C. V. Raman', "C. V. Raman\nPhysicist"],
            'plain section heading' => [null, "Professional Summary\nAccountant with five years."],
            'body paragraph' => [null, str_repeat('Accountant with experience. ', 10)],
        ];
    }

    // ── Bullets ─────────────────────────────────────────────────────────────────

    public function test_rewrites_never_add_a_claim_or_raise_a_role(): void
    {
        $inflated = '/spearhead|engineered|streamlin|optimi[sz]|delivered|\bled\b|بكفاءة|رفعت كفاءة|قدت/iu';
        foreach ([
            false => ['Assisted with payroll processing', 'Helped with yearly audits', 'Coordinated events', 'Negotiated supplier contracts', 'Managed five branches', 'Developed reports', 'Updated records', 'Worked on the new website', 'Responsible for payroll', 'Customer service desk duties', 'Responsible for managing staff and preparing reports'],
            true => ['المساعدة في إعداد الرواتب', 'نسقت الاجتماعات الأسبوعية', 'تحسين التقارير الشهرية', 'إدارة وتنظيم الفعاليات', 'خدمة العملاء في الفرع', 'العمل على مشروع الأرشفة', 'مسؤول عن الصندوق اليومي'],
        ] as $isAr => $bullets) {
            foreach ($bullets as $bullet) {
                $after = $this->rewrite($bullet, (bool) $isAr);
                $this->assertDoesNotMatchRegularExpression($inflated, $after, $bullet);
                $this->assertSame($after, $this->rewrite($after, (bool) $isAr), 'rewriting twice changes nothing more');
            }
        }
    }

    #[DataProvider('rewriteProvider')]
    public function test_filler_openings_become_the_matching_verb(string $before, string $after, bool $isAr): void
    {
        $this->assertSame($after, $this->rewrite($before, $isAr));
    }

    public static function rewriteProvider(): array
    {
        return [
            ['Responsible for managing five branches', 'Managed five branches', false],
            ['Tasked with preparing monthly reports', 'Prepared monthly reports', false],
            ['Assisted with payroll processing', 'Supported payroll processing', false],
            ['Responsible for managing staff and preparing reports', 'Responsible for managing staff and preparing reports', false],
            ['Coordinated events', 'Coordinated events', false],
            ['مسؤول عن إدارة المستودع', 'أدرت المستودع', true],
            ['كنت مسؤولاً عن متابعة الموردين', 'تابعت الموردين', true],
            ['القيام بإعداد التقارير', 'أعددت التقارير', true],
            ['مسؤول عن إدارة الفريق وتطوير الخطط', 'توليت إدارة الفريق وتطوير الخطط', true],
            ['المساعدة في الجرد', 'ساعدت في الجرد', true],
            ['إدارة وتنظيم الفعاليات', 'إدارة وتنظيم الفعاليات', true],
        ];
    }
}
