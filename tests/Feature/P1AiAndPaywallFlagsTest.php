<?php

namespace Tests\Feature;

use App\Contracts\CvAiProvider;
use App\Enums\AiStatus;
use App\Models\AiCallLog;
use App\Models\CvAnalysis;
use App\Models\User;
use App\Services\Ai\AiTimeouts;
use App\Services\Ai\Schemas\JobMatchAdviceSchema;
use App\Services\Ai\Schemas\OperationSchemas;
use App\Services\ClaudeCvService;
use App\Services\CvImprover\CvImproverSuggestionService;
use App\Services\DeepInfraCvService;
use App\Services\HealthMonitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/**
 * Invariants for P1 AI/paywall findings B11, B13, B14, B15, B16, B17, C21, C27.
 */
class P1AiAndPaywallFlagsTest extends TestCase
{
    use RefreshDatabase;

    // ------------------------------------------------------------------ B11

    /**
     * @return array<string, array{string}>
     */
    public static function experienceHeadings(): array
    {
        return [
            'work history' => ['Work History'],
            'career history' => ['Career History'],
            'employment history' => ['Employment History'],
            'professional experience' => ['Professional Experience'],
            'work experience' => ['Work Experience'],
            'experience' => ['Experience'],
        ];
    }

    #[DataProvider('experienceHeadings')]
    public function test_b11_experience_bullets_never_come_from_the_projects_section(string $heading): void
    {
        foreach (['## ', '# ', ''] as $prefix) {
            $resume = "Jane Doe\njane@example.com\n\n{$prefix}{$heading}\n"
                ."- Designed payment gateway integrations for enterprise clients\n"
                ."- Optimized database queries across reporting services\n\n"
                ."{$prefix}Projects\n"
                ."- Personal hobby weather application using public datasets\n"
                ."- Open source markdown converter published on GitHub\n\n"
                ."{$prefix}Education\nBSc Computer Science";

            $bullets = $this->privateCall('extractExperienceBullets', [$resume, 10]);

            $this->assertCount(2, $bullets, "prefix [{$prefix}] heading [{$heading}]");
            foreach ($bullets as $bullet) {
                $this->assertStringNotContainsString('hobby', $bullet);
                $this->assertStringNotContainsString('markdown converter', $bullet);
            }
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function summaryHeadings(): array
    {
        return [
            'executive summary' => ['Executive Summary'],
            'career objective' => ['Career Objective'],
            'about me' => ['About Me'],
            'professional summary' => ['Professional Summary'],
            'summary' => ['Summary'],
            'profile' => ['Profile'],
        ];
    }

    #[DataProvider('summaryHeadings')]
    public function test_b11_summary_suggestion_reports_the_existing_summary_as_before(string $heading): void
    {
        $body = 'Backend engineer focused on resilient payment systems and mentoring.';
        $analysis = (new CvAnalysis)->forceFill([
            'resume_text' => "Jane Doe\n\n## {$heading}\n{$body}\n\n## Skills\nPHP, Laravel",
            'target_job_title' => 'Backend Engineer',
            'keywords_found' => ['PHP'],
            'keywords_missing' => [],
            'ai_feedback' => null,
        ]);

        $suggestions = $this->privateCall('generateRawSuggestions', [$analysis, [], 'en']);
        $summary = collect($suggestions)->firstWhere('key', 'summary_strengthen');

        $this->assertNotNull($summary);
        $this->assertSame($body, $summary['before']);
    }

    // ------------------------------------------------------------------ B13

    public function test_b13_experience_section_keeps_role_sub_headings_and_their_bullets(): void
    {
        $service = app(CvImproverSuggestionService::class);
        $pattern = $this->experiencePattern();

        foreach (['## ', '# '] as $prefix) {
            $resume = "{$prefix}Professional Experience\n"
                ."{$prefix}Senior Engineer \u{2014} Acme\n- Built APIs\n\n"
                ."{$prefix}Junior Engineer \u{2014} Globex\n- Fixed bugs\n\n"
                ."{$prefix}Education\nBSc";

            $section = (string) $service->extractHeadingSection($resume, $pattern);

            $this->assertStringContainsString("Senior Engineer \u{2014} Acme", $section);
            $this->assertStringContainsString('- Built APIs', $section);
            $this->assertStringContainsString("Junior Engineer \u{2014} Globex", $section);
            $this->assertStringContainsString('- Fixed bugs', $section);
            $this->assertStringNotContainsString('BSc', $section);
        }
    }

    public function test_b13_every_block_matching_the_heading_pattern_is_concatenated_in_order(): void
    {
        $service = app(CvImproverSuggestionService::class);
        $pattern = '/^(?:#{1,3}\s*)?(?:skills|core\s+skills|core\s+competencies|technical\s+skills)\s*:?$/iu';

        $resume = "## Technical Skills\nPHP\n\n## Core Skills\nSystem Design\n\n## Education\nBSc\n\n## Skills\nLeadership";
        $section = (string) $service->extractHeadingSection($resume, $pattern);

        $this->assertStringContainsString('PHP', $section);
        $this->assertStringContainsString('System Design', $section);
        $this->assertStringContainsString('Leadership', $section);
        $this->assertStringNotContainsString('BSc', $section);
        $this->assertLessThan(strpos($section, 'System Design'), strpos($section, 'PHP'));
        $this->assertLessThan(strpos($section, 'Leadership'), strpos($section, 'System Design'));
    }

    public function test_b13_a_non_matching_section_still_ends_a_non_experience_section(): void
    {
        $service = app(CvImproverSuggestionService::class);
        $pattern = '/^(?:#{1,3}\s*)?(?:summary)\s*:?$/iu';

        $section = (string) $service->extractHeadingSection("## Summary\nSeasoned engineer.\n\n## Hobbies\nChess", $pattern);

        $this->assertSame('Seasoned engineer.', $section);
    }

    // ------------------------------------------------------------------ B14

    public function test_b14_openai_strict_schema_carries_no_unsupported_length_keywords(): void
    {
        $format = OperationSchemas::responseFormat(JobMatchAdviceSchema::NAME);

        $this->assertTrue($format['json_schema']['strict']);
        $this->assertSame(JobMatchAdviceSchema::anthropicSchema(), $format['json_schema']['schema']);

        $keys = $this->collectKeys($format['json_schema']['schema']);
        foreach (['maxItems', 'maxLength', 'minItems', 'minLength'] as $unsupported) {
            $this->assertNotContains($unsupported, $keys, "{$unsupported} is rejected by OpenAI strict mode.");
        }

        // The caps remain in the shared schema (guard + descriptions), they are not lost.
        $this->assertContains('maxItems', $this->collectKeys(JobMatchAdviceSchema::schema()));
    }

    // ------------------------------------------------------------------ B15

    /**
     * @return array<string, array{string}>
     */
    public static function claudeAliases(): array
    {
        return ['claude' => ['claude'], 'anthropic' => ['anthropic'], 'upper' => [' Claude ']];
    }

    #[DataProvider('claudeAliases')]
    public function test_b15_claude_worst_case_includes_the_gemini_fallback_layer(string $alias): void
    {
        config([
            'services.cv_ai.provider' => $alias,
            'services.anthropic.generate_timeout' => 75,
            'gemini.generate_timeout' => 75,
            'gemini.api_key' => 'test-gemini-key',
        ]);

        $claudeOnly = AiTimeouts::layerWorstCaseSeconds(AiTimeouts::ANTHROPIC_LONG_BUDGET_SECONDS, 75);
        $geminiLayer = AiTimeouts::layerWorstCaseSeconds(AiTimeouts::FALLBACK_BUDGET_SECONDS, 75);

        $this->assertSame($claudeOnly + $geminiLayer, AiTimeouts::worstCaseJobAttemptSeconds());
        $this->assertGreaterThanOrEqual(AiTimeouts::JOB_SECONDS, AiTimeouts::worstCaseJobAttemptSeconds());

        config(['gemini.api_key' => null]);
        $this->assertSame($claudeOnly, AiTimeouts::worstCaseJobAttemptSeconds());
    }

    public function test_b15_gemini_aliases_price_gemini_then_openai_layers(): void
    {
        config([
            'gemini.generate_timeout' => 75,
            'services.openai.timeout' => 30,
        ]);
        $expected = AiTimeouts::layerWorstCaseSeconds(AiTimeouts::FALLBACK_BUDGET_SECONDS, 75)
            + AiTimeouts::layerWorstCaseSeconds(AiTimeouts::HTTP_BUDGET_SECONDS, 30);

        foreach (['gemini', 'google', 'GOOGLE'] as $alias) {
            config(['services.cv_ai.provider' => $alias]);
            $this->assertSame($expected, AiTimeouts::worstCaseJobAttemptSeconds(), $alias);
        }
    }

    public function test_b15_deepinfra_family_keeps_the_deepinfra_plus_openai_layers(): void
    {
        $expected = AiTimeouts::layerWorstCaseSeconds(AiTimeouts::FALLBACK_BUDGET_SECONDS, (int) config('services.deepinfra.generate_timeout'))
            + AiTimeouts::layerWorstCaseSeconds(AiTimeouts::HTTP_BUDGET_SECONDS, (int) config('services.openai.timeout'));

        foreach (['openai', 'deepinfra', 'qwen', 'kimi'] as $provider) {
            config(['services.cv_ai.provider' => $provider]);
            $this->assertSame($expected, AiTimeouts::worstCaseJobAttemptSeconds(), $provider);
        }
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function nonPositiveTimeouts(): array
    {
        $cases = [];
        foreach (['services.deepinfra.generate_timeout', 'services.deepinfra.timeout', 'services.openai.timeout', 'services.anthropic.timeout'] as $knob) {
            foreach ([0, -1, -30] as $value) {
                $cases["{$knob}={$value}"] = [$knob, $value];
            }
        }

        return $cases;
    }

    #[DataProvider('nonPositiveTimeouts')]
    public function test_b15_health_check_rejects_non_positive_timeout_knobs(string $knob, int $value): void
    {
        config(['health.queue.enabled' => false]);
        app(HealthMonitor::class)->assertHealthy(); // baseline is healthy

        config([$knob => $value]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must be a positive number of seconds');
        app(HealthMonitor::class)->assertHealthy();
    }

    // ------------------------------------------------------------------ B16

    public function test_b16_claude_stores_total_prompt_tokens_so_cached_never_exceeds_input(): void
    {
        $method = new ReflectionMethod(ClaudeCvService::class, 'logAiCall');

        foreach ([[200, 0, 1800], [10, 500, 0], [0, 0, 0], [123, 456, 789]] as [$input, $creation, $read]) {
            AiCallLog::query()->delete();
            $method->invoke(app(ClaudeCvService::class), 'classify_document', 'claude-test', [
                'usage' => [
                    'input_tokens' => $input,
                    'output_tokens' => 500,
                    'cache_creation_input_tokens' => $creation,
                    'cache_read_input_tokens' => $read,
                ],
            ], 12);

            $row = AiCallLog::query()->sole();
            $this->assertSame($input + $creation + $read, $row->input_tokens);
            $this->assertSame($read, $row->cached_tokens);
            $this->assertLessThanOrEqual($row->input_tokens, $row->cached_tokens);
        }
    }

    public function test_b16_cost_report_prices_each_provider_and_totals_equal_the_row_sum(): void
    {
        $tokens = ['input_tokens' => 4_000_000, 'output_tokens' => 2_000_000, 'cached_tokens' => 1_000_000];
        $rows = [
            'op_openai' => [['openai', 'gpt-test']],
            'op_anthropic' => [['anthropic', 'claude-test']],
            'op_gemini' => [['gemini', 'gemini-test']],
            'op_deepinfra' => [['deepinfra', 'qwen-test']],
            'op_mixed' => [['openai', 'gpt-test'], ['gemini', 'gemini-test']],
        ];
        foreach ($rows as $operation => $calls) {
            foreach ($calls as [$provider, $model]) {
                AiCallLog::create(array_merge($tokens, [
                    'provider' => $provider,
                    'model' => $model,
                    'operation' => $operation,
                    'duration_ms' => 100,
                    'was_response_cache_hit' => false,
                ]));
            }
        }

        $this->assertSame(0, Artisan::call('ai:cost-report', ['--days' => 1]));
        $output = Artisan::output();

        $spend = [];
        foreach (array_keys($rows) as $operation) {
            $this->assertSame(1, preg_match('/^\|\s*'.$operation.'\s*\|(.*)\|\r?$/m', $output, $m), $operation);
            $cells = array_map('trim', explode('|', $m[1]));
            $spend[$operation] = (float) str_replace(['$', ','], '', end($cells));
            $rate = (float) rtrim($cells[4], '%');
            $this->assertLessThanOrEqual(100.0, $rate, "{$operation} cache rate must never exceed 100%.");
        }

        // Providers are priced differently (not all at one flat rate)...
        $this->assertCount(4, array_unique([
            $spend['op_openai'], $spend['op_anthropic'], $spend['op_gemini'], $spend['op_deepinfra'],
        ]));
        // ...a mixed-provider row equals its parts priced separately...
        $this->assertEqualsWithDelta($spend['op_openai'] + $spend['op_gemini'], $spend['op_mixed'], 0.0002);
        // ...and Totals equals the sum of the row spends.
        $this->assertSame(1, preg_match('/est\. spend=\$([\d,]+\.\d{4})/', $output, $total));
        $this->assertEqualsWithDelta(array_sum($spend), (float) str_replace(',', '', $total[1]), 0.0005);
    }

    // ------------------------------------------------------------------ B17

    /**
     * @return array<string, array{mixed, bool|null}>
     */
    public static function isResumeValues(): array
    {
        return [
            'string false' => ['false', false],
            'string FALSE' => ['FALSE', false],
            'string 0' => ['0', false],
            'string no' => ['no', false],
            'string off' => ['off', false],
            'int 0' => [0, false],
            'bool false' => [false, false],
            'string true' => ['true', true],
            'string True' => ['True', true],
            'string 1' => ['1', true],
            'string yes' => ['yes', true],
            'int 1' => [1, true],
            'bool true' => [true, true],
            'garbage' => ['maybe-ish', null],
        ];
    }

    #[DataProvider('isResumeValues')]
    public function test_b17_deepinfra_normalizes_is_resume_to_a_real_boolean(mixed $raw, ?bool $expected): void
    {
        config([
            'services.deepinfra.api_key' => 'test-deepinfra-key',
            'services.deepinfra.base_url' => 'https://api.deepinfra.com/v1/openai',
            'services.openai.api_key' => null,
        ]);
        Http::fake([
            'https://api.deepinfra.com/v1/openai/chat/completions' => Http::response([
                'choices' => [[
                    'index' => 0,
                    'message' => ['role' => 'assistant', 'content' => json_encode([
                        'is_resume' => $raw,
                        'document_type' => 'bank_receipt',
                        'confidence' => 0.9,
                        'reason_ar' => 'x',
                        'reason_en' => 'y',
                    ])],
                    'finish_reason' => 'stop',
                ]],
                'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
            ]),
        ]);

        $result = app(DeepInfraCvService::class)->classifyDocument('Transfer receipt 1,000 SAR');

        if ($expected === null) {
            $this->assertArrayNotHasKey('is_resume', $result);
        } else {
            $this->assertSame($expected, $result['is_resume']);
        }
    }

    // ------------------------------------------------------------------ C21

    /**
     * @return array<string, array{string}>
     */
    public static function deepInfraAliases(): array
    {
        return ['deepinfra' => ['deepinfra'], 'qwen' => ['qwen'], 'kimi' => ['kimi'], 'mixed case' => ['DeepInfra']];
    }

    #[DataProvider('deepInfraAliases')]
    public function test_c21_deepinfra_aliases_resolve_the_deepinfra_driver(string $alias): void
    {
        config(['services.cv_ai.provider' => $alias, 'services.cv_ai.response_cache_enabled' => false]);
        app()->forgetInstance(CvAiProvider::class);

        $this->assertInstanceOf(DeepInfraCvService::class, app(CvAiProvider::class));
    }

    public function test_c21_existing_aliases_and_unknown_drivers_are_unchanged(): void
    {
        config(['services.cv_ai.response_cache_enabled' => false]);

        foreach (['openai' => \App\Services\OpenAiCvService::class, 'claude' => ClaudeCvService::class, 'anthropic' => ClaudeCvService::class, 'gemini' => \App\Services\GeminiCvService::class, 'google' => \App\Services\GeminiCvService::class] as $driver => $class) {
            config(['services.cv_ai.provider' => $driver]);
            app()->forgetInstance(CvAiProvider::class);
            $this->assertInstanceOf($class, app(CvAiProvider::class), $driver);
        }

        config(['services.cv_ai.provider' => 'not-a-provider']);
        app()->forgetInstance(CvAiProvider::class);
        $this->expectException(\InvalidArgumentException::class);
        app(CvAiProvider::class);
    }

    // ------------------------------------------------------------------ C27

    /**
     * @return array<string, array{int, int}>
     */
    public static function keywordCounts(): array
    {
        return ['over limit' => [5, 2], 'one over' => [3, 2], 'exactly at limit' => [2, 2], 'under limit' => [1, 2], 'limit zero' => [4, 0]];
    }

    #[DataProvider('keywordCounts')]
    public function test_c27_free_keyword_truncation_is_reported_as_locked_content(int $found, int $limit): void
    {
        $this->enforceMonetization();
        config(['monetization.free.analysis.keywords_found' => $limit]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $keywords = array_map(static fn (int $i): string => "keyword{$i}", range(1, $found));
        $analysis = CvAnalysis::create([
            'user_id' => $user->id,
            'target_job_title' => 'Engineer',
            'input_method' => 'text',
            'resume_text' => 'Backend developer with five years of experience building APIs.',
            'raw_text' => 'Backend developer with five years of experience.',
            'score_total' => 62,
            'grade' => 'C',
            'job_match' => 55,
            'criteria' => ['format' => ['score' => 3, 'max' => 15, 'label' => 'Format']],
            'strengths' => [],
            'weaknesses' => [],
            'keywords_found' => $keywords,
            'keywords_missing' => [],
            'quick_wins' => [],
            'ai_status' => AiStatus::Failed,
            'ai_feedback' => null,
        ]);

        $response = $this->getJson("/api/cv-analyses/{$analysis->id}")->assertOk();

        $hidden = max(0, $found - $limit);
        $this->assertCount(min($found, $limit), $response->json('data.keywords_found'));
        $this->assertSame($hidden, $response->json('data.access.hidden.keywords_found'));
        $this->assertSame($hidden > 0, $response->json('data.access.is_locked'));
        $this->assertSame($hidden, $response->json('data.access.hidden_total'));
    }

    // -------------------------------------------------------------- helpers

    private function experiencePattern(): string
    {
        return '/^(?:#{1,3}\s*)?(?:professional\s+experience|work\s+experience|experience|work\s+history|career\s+history|employment\s+history)\s*:?$/iu';
    }

    /**
     * @param  list<mixed>  $arguments
     */
    private function privateCall(string $method, array $arguments): mixed
    {
        $reflection = new ReflectionMethod(CvImproverSuggestionService::class, $method);

        return $reflection->invokeArgs(app(CvImproverSuggestionService::class), $arguments);
    }

    /**
     * @param  array<mixed>  $schema
     * @return list<string>
     */
    private function collectKeys(array $schema): array
    {
        $keys = [];
        $walk = static function (array $node) use (&$walk, &$keys): void {
            foreach ($node as $key => $value) {
                if (is_string($key)) {
                    $keys[] = $key;
                }
                if (is_array($value)) {
                    $walk($value);
                }
            }
        };
        $walk($schema);

        return array_values(array_unique($keys));
    }
}
