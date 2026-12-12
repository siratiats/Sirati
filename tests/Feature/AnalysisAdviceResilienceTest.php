<?php

namespace Tests\Feature;

use App\Contracts\CvAiProvider;
use App\Enums\AiStatus;
use App\Exceptions\AiRefusalException;
use App\Exceptions\AiTruncationException;
use App\Jobs\GenerateCvAdviceJob;
use App\Models\CvAnalysis;
use App\Models\User;
use App\Services\Ai\AiCallContext;
use App\Services\Ai\CachedCvAiProvider;
use App\Services\Ai\Prompts\AnalysisAdviceSystemPrompt;
use App\Services\Ai\Schemas\AnalysisAdviceSchema;
use App\Services\Ai\Schemas\OperationSchemas;
use App\Services\AtsScoringService;
use App\Services\ClaudeCvService;
use App\Services\DeepInfraCvService;
use App\Services\GeminiCvService;
use App\Services\OpenAiCvService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

class AnalysisAdviceResilienceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.cv_ai.response_cache_enabled' => false,
            'services.openai.api_key' => '',
            'services.openai.model' => 'gpt-4.1-mini',
            'services.openai.base_url' => 'https://api.openai.com/v1',
            'services.anthropic.api_key' => '',
            'services.anthropic.model' => 'claude-haiku-4-5',
            'services.anthropic.base_url' => 'https://api.anthropic.com/v1',
            'gemini.api_key' => '',
            'gemini.model' => 'gemini-2.5-flash',
            'gemini.base_url' => 'https://generativelanguage.googleapis.com/v1beta',
        ]);
    }

    public function test_schema_max_tokens_and_prompt_version_and_token_diet_invariants(): void
    {
        $this->assertSame(8192, AnalysisAdviceSchema::MAX_TOKENS);
        $this->assertSame(8192, OperationSchemas::maxTokens(AnalysisAdviceSchema::NAME));
        $this->assertGreaterThanOrEqual(2, (int) AnalysisAdviceSystemPrompt::VERSION);
        $this->assertGreaterThanOrEqual(15, (int) CachedCvAiProvider::PROMPT_VERSION);

        $prompt = new AnalysisAdviceSystemPrompt;
        $systemText = $prompt->build();
        $tokenCount = $prompt->tokenCount('gpt-4.1-mini');

        $this->assertGreaterThanOrEqual(
            1024,
            $tokenCount,
            "System prompt must remain >= 1024 tokens for OpenAI prompt caching; got {$tokenCount}.",
        );
        $this->assertStringStartsWith(AnalysisAdviceSystemPrompt::ROLE_INSTRUCTION, $systemText);
        $this->assertStringContainsString('<= 45 words', $systemText);
        $this->assertStringContainsString('max 4 high-impact items (<= 18 words each)', $systemText);
        $this->assertStringContainsString('<= 55 words', $systemText);
        $this->assertStringContainsString('max 6 items', $systemText);
        $this->assertStringContainsString('after (<= 22 words)', $systemText);
        $this->assertStringContainsString('reason (<= 14 words)', $systemText);
        $this->assertStringContainsString('max 3 items (<= 16 words each; [] when none)', $systemText);

        $userMessage = AnalysisAdviceSystemPrompt::userMessage(
            ['total' => 65, 'grade' => 'C'],
            'Experienced engineer with Laravel and SQL.',
            'Backend Engineer',
        );
        $this->assertStringContainsString('<= 45 words', $userMessage);
        $this->assertStringContainsString('max 4 high-impact items', $userMessage);
        $this->assertStringContainsString('max 6 items', $userMessage);
        $this->assertStringContainsString('max 3 items', $userMessage);

        $conciseRetryMessage = AnalysisAdviceSystemPrompt::conciseRetryUserMessage($userMessage);
        $this->assertStringStartsWith($userMessage, $conciseRetryMessage);
        $this->assertStringContainsString('at most 3 top_priorities', $conciseRetryMessage);
        $this->assertStringContainsString('at most 2 bullet_improvements', $conciseRetryMessage);
        $this->assertStringContainsString('<= 12 words per item', $conciseRetryMessage);
    }

    public function test_claude_truncation_triggers_concise_retry_and_succeeds(): void
    {
        config(['services.anthropic.api_key' => 'test-anthropic-key']);

        $validPayload = $this->validAdvicePayload();

        Http::fake([
            'https://api.anthropic.com/v1/messages' => Http::sequence()
                ->push([
                    'stop_reason' => 'max_tokens',
                    'content' => [['type' => 'text', 'text' => '{"executive_summary":"partial']],
                    'usage' => ['input_tokens' => 1500, 'output_tokens' => 8192],
                ], 200)
                ->push([
                    'stop_reason' => 'end_turn',
                    'content' => [['type' => 'text', 'text' => json_encode($validPayload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]],
                    'usage' => ['input_tokens' => 1550, 'output_tokens' => 900],
                ], 200),
        ]);

        $result = app(ClaudeCvService::class)->analysisAdvice(
            ['total' => 72, 'grade' => 'B'],
            'سيرة ذاتية لمطور أنظمة خلفية بخبرة 5 سنوات في Laravel وMySQL.',
            'مهندس برمجيات',
        );

        $this->assertSame($validPayload, $result);

        $requests = [];
        Http::assertSent(function ($request) use (&$requests): bool {
            $requests[] = $request->data();

            return true;
        });

        $this->assertCount(2, $requests);
        $this->assertSame(8192, $requests[0]['max_tokens']);
        $this->assertSame(8192, $requests[1]['max_tokens']);
        $this->assertSame($requests[0]['system'], $requests[1]['system']);

        $firstUser = (string) ($requests[0]['messages'][0]['content'] ?? '');
        $secondUser = (string) ($requests[1]['messages'][0]['content'] ?? '');
        $this->assertStringNotContainsString('ULTRA-CONCISE RETRY', $firstUser);
        $this->assertStringContainsString('ULTRA-CONCISE RETRY', $secondUser);
        $this->assertStringContainsString('at most 3 top_priorities', $secondUser);
        $this->assertStringContainsString('at most 2 bullet_improvements', $secondUser);
    }

    public function test_openai_truncation_triggers_concise_retry_and_succeeds(): void
    {
        config(['services.openai.api_key' => 'test-openai-key']);

        $validPayload = $this->validAdvicePayload();

        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::sequence()
                ->push([
                    'choices' => [[
                        'finish_reason' => 'length',
                        'message' => ['content' => '{"executive_summary":"partial'],
                    ]],
                    'usage' => ['prompt_tokens' => 1600, 'completion_tokens' => 8192],
                ], 200)
                ->push([
                    'choices' => [[
                        'finish_reason' => 'stop',
                        'message' => ['content' => json_encode($validPayload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
                    ]],
                    'usage' => ['prompt_tokens' => 1650, 'completion_tokens' => 850],
                ], 200),
        ]);

        $result = app(OpenAiCvService::class)->analysisAdvice(
            ['total' => 70, 'grade' => 'B'],
            'Backend engineer building PHP and Laravel APIs.',
            'Backend Engineer',
        );

        $this->assertSame($validPayload, $result);

        $requests = [];
        Http::assertSent(function ($request) use (&$requests): bool {
            $requests[] = $request->data();

            return true;
        });

        $this->assertCount(2, $requests);
        $this->assertSame(8192, $requests[0]['max_tokens']);
        $this->assertSame(8192, $requests[1]['max_tokens']);
        $this->assertSame($requests[0]['messages'][0]['content'], $requests[1]['messages'][0]['content']);

        $firstUser = (string) ($requests[0]['messages'][1]['content'] ?? '');
        $secondUser = (string) ($requests[1]['messages'][1]['content'] ?? '');
        $this->assertStringNotContainsString('ULTRA-CONCISE RETRY', $firstUser);
        $this->assertStringContainsString('ULTRA-CONCISE RETRY', $secondUser);
    }

    public function test_claude_double_truncation_falls_back_to_gemini_when_configured(): void
    {
        config([
            'services.anthropic.api_key' => 'test-anthropic-key',
            'gemini.api_key' => 'test-gemini-key',
        ]);

        AiCallContext::clear();
        $fallbackPayload = $this->validAdvicePayload();

        Http::fake([
            'https://api.anthropic.com/v1/messages' => Http::response([
                'stop_reason' => 'max_tokens',
                'content' => [['type' => 'text', 'text' => '{"executive_summary":"cut']],
                'usage' => ['input_tokens' => 1500, 'output_tokens' => 8192],
            ], 200),
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => [
                        'parts' => [[
                            'text' => json_encode($fallbackPayload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                        ]],
                    ],
                ]],
                'usageMetadata' => ['promptTokenCount' => 1400, 'candidatesTokenCount' => 700],
            ], 200),
        ]);

        $result = app(ClaudeCvService::class)->analysisAdvice(
            ['total' => 60, 'grade' => 'C'],
            'Verbose Arabic CV text with extensive project history.',
            'مدير مشاريع',
        );

        $this->assertSame($fallbackPayload, $result);
        Http::assertSentCount(3); // 2 Claude (primary + concise retry) + 1 Gemini fallback

        [$servedProvider, $servedModel] = AiCallContext::pull();
        $this->assertSame('gemini', $servedProvider);
        $this->assertSame('gemini-2.5-flash', $servedModel);
    }

    public function test_openai_and_gemini_double_truncation_does_not_recurse_infinitely(): void
    {
        config([
            'services.openai.api_key' => 'test-openai-key',
            'gemini.api_key' => 'test-gemini-key',
        ]);

        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response([
                'choices' => [[
                    'finish_reason' => 'length',
                    'message' => ['content' => '{"executive_summary":"cut'],
                ]],
                'usage' => ['prompt_tokens' => 1500, 'completion_tokens' => 8192],
            ], 200),
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'MAX_TOKENS',
                    'content' => [
                        'parts' => [['text' => '{"executive_summary":"cut']],
                    ],
                ]],
                'usageMetadata' => ['promptTokenCount' => 1400, 'candidatesTokenCount' => 8192],
            ], 200),
        ]);

        try {
            app(OpenAiCvService::class)->analysisAdvice(
                ['total' => 58, 'grade' => 'D'],
                'Very long CV text.',
                'Data Analyst',
            );
            $this->fail('Expected AiTruncationException when both OpenAI and Gemini truncate.');
        } catch (AiTruncationException $exception) {
            $this->assertStringStartsWith(AiTruncationException::CODE, $exception->getMessage());
        }

        // Exactly 2 OpenAI calls (primary + concise retry) + 2 Gemini calls (primary + concise retry).
        Http::assertSentCount(4);
    }

    public function test_mixed_http_error_and_truncation_does_not_recurse_back_to_failed_primary(): void
    {
        config([
            'services.openai.api_key' => 'test-openai-key',
            'gemini.api_key' => 'test-gemini-key',
        ]);

        // Direction 1: OpenAI HTTP 400 -> Gemini truncates twice -> must NOT bounce back to OpenAI or re-invoke Gemini.
        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response(['error' => 'bad request'], 400),
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'MAX_TOKENS',
                    'content' => [
                        'parts' => [['text' => '{"executive_summary":"cut']],
                    ],
                ]],
                'usageMetadata' => ['promptTokenCount' => 1400, 'candidatesTokenCount' => 8192],
            ], 200),
        ]);

        try {
            app(OpenAiCvService::class)->analysisAdvice(
                ['total' => 58, 'grade' => 'D'],
                'Long CV text.',
                'Data Analyst',
            );
            $this->fail('Expected AiTruncationException when Gemini fallback truncates twice.');
        } catch (AiTruncationException $exception) {
            $this->assertStringStartsWith(AiTruncationException::CODE, $exception->getMessage());
        }

        // 1 OpenAI HTTP 400 + 2 Gemini calls (primary + concise retry) = 3 total.
        Http::assertSentCount(3);
    }

    public function test_mixed_truncation_and_http_error_does_not_recurse_back_to_failed_primary(): void
    {
        config([
            'services.openai.api_key' => 'test-openai-key',
            'gemini.api_key' => 'test-gemini-key',
        ]);

        // Direction 2: OpenAI truncates twice -> Gemini HTTP 400 -> must NOT bounce back to OpenAI.
        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response([
                'choices' => [[
                    'finish_reason' => 'length',
                    'message' => ['content' => '{"executive_summary":"cut'],
                ]],
                'usage' => ['prompt_tokens' => 1500, 'completion_tokens' => 8192],
            ], 200),
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'bad request'], 400),
        ]);

        try {
            app(OpenAiCvService::class)->analysisAdvice(
                ['total' => 58, 'grade' => 'D'],
                'Long CV text.',
                'Data Analyst',
            );
            $this->fail('Expected RequestException when Gemini fallback returns HTTP 400.');
        } catch (RequestException $exception) {
            $this->assertSame(400, $exception->response->status());
        }

        // 2 OpenAI calls (primary + concise retry) + 1 Gemini HTTP 400 = 3 total.
        Http::assertSentCount(3);
    }

    public function test_deepinfra_analysis_advice_recovers_from_truncation_and_uses_long_timeout_for_enhance_from_analysis(): void
    {
        config([
            'services.deepinfra.api_key' => 'test-deepinfra-key',
            'services.deepinfra.base_url' => 'https://api.deepinfra.com/v1/openai',
            'services.deepinfra.timeout' => 45,
            'services.deepinfra.generate_timeout' => 90,
            'services.openai.api_key' => 'test-openai-key',
        ]);

        $validPayload = $this->validAdvicePayload();

        Http::fake([
            'https://api.deepinfra.com/v1/openai/chat/completions' => Http::sequence()
                ->push([
                    'choices' => [[
                        'finish_reason' => 'length',
                        'message' => ['content' => '{"executive_summary":"partial'],
                    ]],
                    'usage' => ['prompt_tokens' => 1400, 'completion_tokens' => 8192],
                ], 200)
                ->push([
                    'choices' => [[
                        'finish_reason' => 'stop',
                        'message' => ['content' => json_encode($validPayload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
                    ]],
                    'usage' => ['prompt_tokens' => 1450, 'completion_tokens' => 800],
                ], 200),
        ]);

        $deepInfra = app(DeepInfraCvService::class);
        $result = $deepInfra->analysisAdvice(
            ['total' => 68, 'grade' => 'C'],
            'Backend engineer building APIs.',
            'Backend Engineer',
        );

        $this->assertSame($validPayload, $result);
        Http::assertSentCount(2);

        $timeoutFor = new ReflectionMethod(DeepInfraCvService::class, 'timeoutFor');
        $this->assertSame(90, $timeoutFor->invoke($deepInfra, 'enhance_from_analysis'));
        $this->assertSame(90, $timeoutFor->invoke($deepInfra, 'generate_cv'));
        $this->assertSame(45, $timeoutFor->invoke($deepInfra, 'classify_document'));
    }

    public function test_double_truncation_without_fallback_throws_cleanly(): void
    {
        config([
            'services.anthropic.api_key' => 'test-anthropic-key',
            'gemini.api_key' => '',
        ]);

        Http::fake([
            'https://api.anthropic.com/v1/messages' => Http::response([
                'stop_reason' => 'max_tokens',
                'content' => [['type' => 'text', 'text' => '{"executive_summary":"cut']],
                'usage' => ['input_tokens' => 1500, 'output_tokens' => 8192],
            ], 200),
        ]);

        try {
            app(ClaudeCvService::class)->analysisAdvice(
                ['total' => 55, 'grade' => 'D'],
                'Long CV text.',
                'Software Engineer',
            );
            $this->fail('Expected AiTruncationException after double truncation.');
        } catch (AiTruncationException $exception) {
            $this->assertStringStartsWith(AiTruncationException::CODE, $exception->getMessage());
        }

        Http::assertSentCount(2);
    }

    public function test_generate_cv_advice_job_logs_structured_metadata_without_pii_on_truncation(): void
    {
        config([
            'services.cv_ai.provider' => 'claude',
            'services.anthropic.model' => 'claude-haiku-4-5',
        ]);

        $user = User::factory()->create();
        $piiName = 'Abdullah Al-Mansour';
        $piiEmail = 'abdullah.secret.candidate@example.com';
        $piiPhone = '+966501234567';

        $analysis = $this->createAnalysis(
            $user,
            'Senior Backend Engineer',
            "{$piiName}\n{$piiEmail}\n{$piiPhone}\nExperience: Built payment gateways at Acme Corp.",
        );

        $provider = Mockery::mock(CvAiProvider::class);
        $provider->shouldReceive('isConfigured')->once()->andReturnTrue();
        $provider->shouldReceive('analysisAdvice')
            ->once()
            ->andThrow(new AiTruncationException);

        $capturedContext = null;
        Log::shouldReceive('error')
            ->once()
            ->withArgs(function (string $message, array $context) use (&$capturedContext): bool {
                $capturedContext = $context;

                return $message === 'ai.analysis_advice.failed';
            });
        Log::shouldReceive('warning')->zeroOrMoreTimes();
        Log::shouldReceive('info')->zeroOrMoreTimes();

        (new GenerateCvAdviceJob($analysis->id))
            ->handle($provider, app(AtsScoringService::class));

        $analysis->refresh();
        $this->assertSame(AiStatus::Failed, $analysis->ai_status);
        $this->assertStringStartsWith(AiTruncationException::CODE, (string) $analysis->ai_error);

        $this->assertSame([
            'analysis_id' => $analysis->id,
            'provider' => 'anthropic',
            'model' => 'claude-haiku-4-5',
            'error_class' => AiTruncationException::class,
            'truncated' => true,
        ], $capturedContext);

        $serialized = json_encode($capturedContext, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($piiName, $serialized);
        $this->assertStringNotContainsString($piiEmail, $serialized);
        $this->assertStringNotContainsString($piiPhone, $serialized);
        $this->assertStringNotContainsString('Acme Corp', $serialized);
    }

    public function test_generate_cv_advice_job_logs_non_truncation_failure_with_truncated_false(): void
    {
        config([
            'services.cv_ai.provider' => 'openai',
            'services.openai.model' => 'gpt-4.1-mini',
        ]);

        $user = User::factory()->create();
        $analysis = $this->createAnalysis(
            $user,
            'Product Manager',
            'Confidential Resume Text — Sara Al-Harbi — sara@private.test',
        );

        $provider = Mockery::mock(CvAiProvider::class);
        $provider->shouldReceive('isConfigured')->once()->andReturnTrue();
        $provider->shouldReceive('analysisAdvice')
            ->once()
            ->andThrow(new AiRefusalException('Refused for policy reasons'));

        $capturedContext = null;
        Log::shouldReceive('error')
            ->once()
            ->withArgs(function (string $message, array $context) use (&$capturedContext): bool {
                $capturedContext = $context;

                return $message === 'ai.analysis_advice.failed';
            });
        Log::shouldReceive('warning')->zeroOrMoreTimes();
        Log::shouldReceive('info')->zeroOrMoreTimes();

        (new GenerateCvAdviceJob($analysis->id))
            ->handle($provider, app(AtsScoringService::class));

        $analysis->refresh();
        $this->assertSame(AiStatus::Failed, $analysis->ai_status);
        $this->assertSame([
            'analysis_id' => $analysis->id,
            'provider' => 'openai',
            'model' => 'gpt-4.1-mini',
            'error_class' => AiRefusalException::class,
            'truncated' => false,
        ], $capturedContext);
    }

    public function test_generate_cv_advice_job_logs_generic_exception_before_rethrowing(): void
    {
        config([
            'services.cv_ai.provider' => 'openai',
            'services.openai.model' => 'gpt-4.1-mini',
        ]);

        $user = User::factory()->create();
        $analysis = $this->createAnalysis(
            $user,
            'DevOps Engineer',
            'Private CV text for Khaled.',
        );

        $provider = Mockery::mock(CvAiProvider::class);
        $provider->shouldReceive('isConfigured')->once()->andReturnTrue();
        $provider->shouldReceive('analysisAdvice')
            ->once()
            ->andThrow(new RuntimeException('Upstream 503 error'));

        $capturedContext = null;
        Log::shouldReceive('error')
            ->once()
            ->withArgs(function (string $message, array $context) use (&$capturedContext): bool {
                $capturedContext = $context;

                return $message === 'ai.analysis_advice.failed';
            });
        Log::shouldReceive('warning')->zeroOrMoreTimes();
        Log::shouldReceive('info')->zeroOrMoreTimes();

        try {
            (new GenerateCvAdviceJob($analysis->id))
                ->handle($provider, app(AtsScoringService::class));
            $this->fail('Expected RuntimeException to be rethrown for queue retry.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Upstream 503 error', $exception->getMessage());
        }

        $this->assertSame([
            'analysis_id' => $analysis->id,
            'provider' => 'openai',
            'model' => 'gpt-4.1-mini',
            'error_class' => RuntimeException::class,
            'truncated' => false,
        ], $capturedContext);
    }

    private function createAnalysis(User $user, string $targetJobTitle, string $resumeText): CvAnalysis
    {
        return CvAnalysis::create([
            'user_id' => $user->id,
            'target_job_title' => $targetJobTitle,
            'input_method' => 'paste',
            'resume_text' => $resumeText,
            'score_total' => 70,
            'grade' => 'B',
            'criteria' => [],
            'strengths' => [],
            'weaknesses' => [],
            'keywords_found' => [],
            'keywords_missing' => [],
            'quick_wins' => [],
            'ai_status' => AiStatus::Queued,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validAdvicePayload(): array
    {
        return [
            'executive_summary' => 'سيرة ذاتية قوية تقنياً وتحتاج إبراز الكلمات المفتاحية والنتائج الرقمية.',
            'top_priorities' => [
                'إضافة كلمات مفتاحية مطابقة للوصف الوظيفي',
                'تكميم إنجازات الخبرة بأرقام واضحة',
            ],
            'rewritten_summary' => 'مهندس برمجيات خلفية بخبرة 5 سنوات في Laravel وMySQL وبناء واجهات API.',
            'keyword_recommendations' => ['Laravel', 'REST API', 'MySQL'],
            'bullet_improvements' => [
                [
                    'before' => 'تطوير أنظمة الويب.',
                    'after' => 'طورت واجهات API بـ Laravel وقواعد بيانات MySQL لخدمة الأنظمة الداخلية.',
                    'reason' => 'توضيح الأداة والمخرج بشكل مباشر لـ ATS.',
                ],
            ],
            'warnings' => [],
        ];
    }
}
