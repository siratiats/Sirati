<?php

namespace Tests\Feature;

use App\Contracts\CvAiProvider;
use App\Enums\AiStatus;
use App\Jobs\GenerateCvContentJob;
use App\Models\CvAnalysis;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Services\Ai\PostGenerationInvariantChecker;
use App\Services\Ai\Prompts\EnhanceFromAnalysisPrompt;
use App\Services\Ai\VerifiedCvGenerator;
use App\Services\AtsScoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** No number the user did not supply may reach a stored CV, whichever path generated it. */
class VerifiedCvGenerationTest extends TestCase
{
    use RefreshDatabase;

    private const EXPERIENCE = "Backend Engineer at Acme, 2019 - 2023. Built billing APIs for 12 clients and cut latency by 35%.\nMaintained internal tools and wrote documentation for the support team.";

    /** @return list<string> */
    private function unsupported(string $text, string $facts, ?string $experience = null): array
    {
        return (new PostGenerationInvariantChecker)->unsupportedClaims($text, $facts, $experience ?? $facts);
    }

    private function draft(string ...$bullets): array
    {
        return [
            'headline' => 'Backend Engineer',
            'cv_markdown' => "## Professional Summary\nBackend engineer focused on billing platforms.\n\n## Professional Experience\nBackend Engineer | Acme | 2019 – 2023\n- Built billing APIs for 12 clients.\n- Cut latency by 35%.\n"
                .implode("\n", array_map(static fn (string $b): string => "- {$b}", $bullets)),
        ];
    }

    private function provider(string $method, array|\Throwable ...$replies): CvAiProvider
    {
        $provider = Mockery::mock(CvAiProvider::class);
        $provider->shouldReceive('isConfigured')->andReturn(true);
        $provider->shouldReceive($method)->times(count($replies))->andReturnUsing(function () use (&$replies): array {
            $reply = array_shift($replies);

            return $reply instanceof \Throwable ? throw $reply : $reply;
        });
        $this->app->instance(CvAiProvider::class, $provider);

        return $provider;
    }

    private function form(array $overrides = []): array
    {
        return [
            'full_name' => 'Sara Test', 'email' => 'sara@example.com', 'phone' => '+966501234567', 'linkedin' => null, 'location' => 'Riyadh',
            'target_job_title' => 'Backend Engineer', 'job_description_input' => 'Serve 90000 users and manage 77 engineers.', 'language' => 'en',
            'summary_input' => null, 'skills_input' => 'PHP, Laravel', 'experience_input' => self::EXPERIENCE,
            'education_input' => 'BSc Computer Science, 2018', 'certifications_input' => null, ...$overrides,
        ];
    }

    private function runJob(CvAiProvider $provider, array $payload): GeneratedCv
    {
        Queue::fake();
        $cv = GeneratedCv::create([
            ...array_diff_key($payload, array_flip(['mode', 'enhancement_context'])),
            'user_id' => User::factory()->create()->id, 'form_payload' => $payload, 'ai_status' => AiStatus::Queued, 'generated_markdown' => 'x',
        ]);
        (new GenerateCvContentJob($cv->id))->handle($provider, app(AtsScoringService::class));

        return $cv->refresh();
    }

    // ── What counts as evidence ─────────────────────────────────────────────────

    public function test_dates_and_phones_never_support_a_count(): void
    {
        foreach (['01/2020 - 12/2022', '2020-12-15', 'Phone 0512 151 212', '+966 12 151 1212', '2012 - 2015'] as $source) {
            foreach (['12 engineers', '15 projects', '20 clients', '12 مشروع', '12%'] as $claim) {
                $this->assertSame([$claim], $this->unsupported("Handled {$claim} well", "Engineer at Acme {$source}"), "{$claim} / {$source}");
            }
        }
    }

    public function test_a_number_only_supports_the_same_kind_of_thing(): void
    {
        $kinds = ['12 clients', '12 projects', '12 engineers', '12 months', '12 hours', '12%', '12x', 'SAR 12', '$12'];
        foreach ($kinds as $fact) {
            foreach ($kinds as $claim) {
                $this->assertSame($fact === $claim ? [] : [$claim], $this->unsupported("Did {$claim} there", "Did {$fact} there", ''), "{$claim} / {$fact}");
            }
        }
    }

    #[DataProvider('equivalentProvider')]
    public function test_the_same_amount_in_another_notation_or_language_is_supported(string $claim, string $fact): void
    {
        $this->assertSame([], $this->unsupported("Result: {$claim}.", "Result: {$fact}.", ''));
    }

    public static function equivalentProvider(): array
    {
        $pairs = [
            ['12 engineers', 'team of 12'], ['12 engineers', '١٢ مهندساً'], ['12 موظف', '12 team members'], ['40 مريض', '40 patients'],
            ['25%', '25 percent'], ['25%', '٢٥٪'], ['25%', '25 في المئة'], ['25%', '25 بالمئة'], ['$5M', '5,000,000 USD'],
            ['$1.5M', '1.5 million dollars'], ['5K users', '5,000 users'], ['SAR 500,000', '500 ألف ريال'], ['500000 ريال', 'budget 500000'],
            ['50+ clients', '50 clients'], ['5 سنوات', 'خمس سنوات'], ['5 years', 'five years'], ['2 years', 'سنتين'], ['60 clients', 'sixty clients'],
            ['3x', 'tripled output'], ['20% to 30%', '20-30%'], ['100 employees', 'مئة موظف'],
        ];

        return array_combine(array_map(static fn (array $p): string => implode(' <= ', $p), $pairs), $pairs);
    }

    public function test_names_that_contain_digits_are_not_claims(): void
    {
        foreach (['Led B2B sales', 'Used S3 and EC2', 'Administered M365', 'Upgraded Laravel 11', 'ISO 9001 audits', '24/7 support', 'Worked 2019 – 2023', '05/2020'] as $text) {
            $this->assertSame([], $this->unsupported($text, 'nothing'), $text);
        }
    }

    public function test_years_of_experience_may_be_derived_from_the_work_dates_only(): void
    {
        $this->assertSame([], $this->unsupported('4+ years of experience', 'x', 'Acme 2019 - 2023'));
        $this->assertSame(['5+ years'], $this->unsupported('5+ years of experience', 'x', 'Acme 2019 - 2023'));
        $this->assertSame([], $this->unsupported((date('Y') - 2019).' years', 'x', 'Acme 2019 - Present'));
        $this->assertSame(['4 months'], $this->unsupported('4 months', 'x', 'Acme 2019 - 2023'));
        $this->assertSame(['1 years'], $this->unsupported('1 years', 'x', 'Acme 2019'));
    }

    // ── Removing what is left ───────────────────────────────────────────────────

    public function test_removal_drops_only_what_carries_the_invented_number(): void
    {
        $markdown = "## Summary\nEngineer for 12 clients. Saved $9M a year. Writes docs.\n\n## Awards\n- Top 1% of staff\n\n## Experience\nEngineer | 40 employees | 2019 – 2023\n- Served 12 clients.\n- Grew sales 80%.\n- Wrote docs.";
        $result = (new PostGenerationInvariantChecker)->withoutUnsupportedClaims($markdown, '12 clients');

        $this->assertStringContainsString("## Summary\nEngineer for 12 clients. Writes docs.", $result['markdown']);
        $this->assertStringNotContainsString('Awards', $result['markdown'], 'an emptied section loses its heading');
        $this->assertStringContainsString('2019 – 2023', $result['markdown'], 'a job header keeps its dates');
        $this->assertStringEndsWith("- Served 12 clients.\n- Wrote docs.", $result['markdown']);
        $this->assertCount(4, $result['removed']);
        $this->assertSame([], $this->unsupported($result['markdown'], '12 clients'));

        $clean = "## A\n\n## B\nText";
        $this->assertSame($clean, (new PostGenerationInvariantChecker)->withoutUnsupportedClaims($clean, '')['markdown']);
    }

    // ── The routine ─────────────────────────────────────────────────────────────

    public function test_the_better_draft_wins_and_never_keeps_an_invented_number(): void
    {
        $good = $this->draft('Wrote documentation.');
        $bad = $this->draft('Wrote documentation.', 'Grew revenue 40%.');
        $worse = $this->draft('Grew revenue 45%.', 'Led 77 engineers.');

        foreach (['fixed by retry' => [$bad, $good], 'retry still invents' => [$bad, $bad], 'retry is worse' => [$bad, $worse], 'retry fails' => [$bad, new RuntimeException('down')], 'retry is empty' => [$bad, ['cv_markdown' => '']]] as $case => $replies) {
            $output = (new VerifiedCvGenerator)->generate($this->provider('generateCv', ...$replies), $this->form());

            $this->assertSame([], $this->unsupported($output['cv_markdown'], self::EXPERIENCE), $case);
            foreach (['12 clients', '35%', 'Wrote documentation.'] as $kept) {
                $this->assertStringContainsString($kept, $output['cv_markdown'], $case);
            }
        }
    }

    public function test_an_invented_headline_number_falls_back_to_the_users_title(): void
    {
        $output = (new VerifiedCvGenerator)->generate($this->provider('generateCv', [...$this->draft(), 'headline' => 'Engineer with 15+ years']), $this->form(), retry: false);

        $this->assertSame('', $output['headline']);
    }

    public function test_malformed_utf8_does_not_switch_the_check_off(): void
    {
        $output = (new VerifiedCvGenerator)->generate($this->provider('generateCv', $this->draft("Broken \xC3\x28 text", 'Grew revenue 40%.')), $this->form(), retry: false);

        $this->assertStringNotContainsString('40%', $output['cv_markdown']);
    }

    // ── Both production paths ───────────────────────────────────────────────────

    public function test_queued_generation_never_stores_an_invented_number(): void
    {
        $bad = $this->draft('Served 90000 users.', 'Led 77 engineers.');
        $cv = $this->runJob($this->provider('generateCv', $bad, $bad), $this->form());

        $this->assertSame(AiStatus::Completed, $cv->ai_status);
        $this->assertStoredCvIsClean($cv, ['90000', '77']);
    }

    public function test_synchronous_generation_never_stores_an_invented_number(): void
    {
        $this->provider('generateCv', $this->draft('Served 90000 users.', 'Led 77 engineers.'));
        Sanctum::actingAs(User::factory()->create());

        $id = $this->postJson('/api/generated-cvs', $this->form())->assertCreated()->json('data.id');
        $this->assertStoredCvIsClean(GeneratedCv::findOrFail($id), ['90000', '77']);
    }

    #[DataProvider('pathProvider')]
    public function test_enhancement_never_stores_an_invented_number(bool $async): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $bad = $this->draft('Led 77 engineers.', 'Doubled revenue to $9M.', 'Saved 6 hours weekly.');
        $provider = $this->provider('enhanceFromAnalysis', $bad, $bad);
        $analysis = CvAnalysis::create([
            'user_id' => $user->id, 'target_job_title' => 'Backend Engineer', 'job_description_input' => 'Manage 77 engineers', 'input_method' => 'paste',
            'resume_text' => "Sara Test\nsara@example.com | +966501234567\n\nExperience\n".self::EXPERIENCE."\n\nEducation\nBSc, 2018",
            'score_total' => 60, 'grade' => 'C', 'criteria' => [], 'strengths' => [], 'weaknesses' => [], 'keywords_found' => ['PHP'], 'keywords_missing' => [], 'quick_wins' => [],
            // Text the AI wrote earlier is not evidence.
            'ai_feedback' => ['rewritten_summary' => 'Leader who grew revenue to $9M.'], 'ai_status' => AiStatus::Completed,
        ]);
        Sanctum::actingAs($user);

        $id = $this->withHeaders($async ? ['X-Sirati-Async' => '1'] : [])->postJson("/api/cv-analyses/{$analysis->id}/generated-cv", [
            'language' => 'en', 'gap_answers' => ['metric_answers' => [['id' => 'm1', 'metric' => '6 hours']]],
        ])->assertCreated()->json('data.id');
        $cv = GeneratedCv::findOrFail($id);
        if ($async) {
            (new GenerateCvContentJob($cv->id))->handle($provider, app(AtsScoringService::class));
        }

        $cv->refresh();
        $this->assertStoredCvIsClean($cv, ['77', '$9M']);
        $this->assertStringContainsString('6 hours', $cv->generated_markdown, 'a gap answer is the user speaking');
    }

    public static function pathProvider(): array
    {
        return ['sync' => [false], 'async' => [true]];
    }

    private function assertStoredCvIsClean(GeneratedCv $cv, array $invented): void
    {
        $exported = json_encode($cv->cvDocument()->resolve()->toStructuredSections(), JSON_UNESCAPED_UNICODE);
        foreach ($invented as $number) {
            $this->assertStringNotContainsString($number, $cv->generated_markdown);
            $this->assertStringNotContainsString($number, $exported);
            $this->assertStringNotContainsString($number, (string) ($cv->ai_output['cv_markdown'] ?? ''));
        }
        $this->assertStringContainsString('12 clients', $exported);
        $this->assertStringContainsString('35%', $exported);
    }

    public function test_the_correction_prompt_never_asks_for_an_invented_number(): void
    {
        $prompt = EnhanceFromAnalysisPrompt::userPrompt(['_invariant_corrections' => [
            PostGenerationInvariantChecker::UNVERIFIED_PREFIX.'40%', 'Source CV metric: 35%',
        ]]);
        [$before, $include] = explode('You MUST include every single one', $prompt);

        $this->assertStringContainsString('- 40%', $before);
        $this->assertStringNotContainsString('40%', $include);
        $this->assertStringContainsString('35%', $include);
    }
}
