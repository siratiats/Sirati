<?php

namespace Tests\Feature;

use App\Contracts\CvAiProvider;
use App\Services\Ai\CachedCvAiProvider;
use App\Services\ClaudeCvService;
use App\Services\DeepInfraCvService;
use App\Services\GeminiCvService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GeminiCvServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.api_key' => 'test-claude-key',
            'services.anthropic.model' => 'claude-haiku-5-5',
            'services.anthropic.base_url' => 'https://api.anthropic.com/v1',
            'services.openai.api_key' => '',
            'gemini.api_key' => 'AIza-test-gemini-key',
            'gemini.model' => 'gemini-2.5-flash',
            'gemini.base_url' => '',
        ]);
    }

    public function test_claude_falls_back_to_gemini_when_claude_runs_out_of_credit(): void
    {
        $claudeCalls = 0;
        $geminiCalls = 0;

        Http::fake(function ($request) use (&$claudeCalls, &$geminiCalls) {
            if (str_contains($request->url(), 'api.anthropic.com')) {
                $claudeCalls++;

                return Http::response([
                    'type' => 'error',
                    'error' => [
                        'type' => 'invalid_request_error',
                        'message' => 'Your credit balance is too low to access the Anthropic API.',
                    ],
                ], 400);
            }

            if (str_contains($request->url(), 'generativelanguage.googleapis.com')) {
                $geminiCalls++;

                return Http::response([
                    'candidates' => [[
                        'finishReason' => 'STOP',
                        'content' => [
                            'parts' => [[
                                'text' => json_encode([
                                    'is_resume' => true,
                                    'document_type' => 'resume',
                                    'confidence' => 0.98,
                                    'reason_ar' => 'سيرة ذاتية واضحة.',
                                    'reason_en' => 'Valid resume.',
                                ], JSON_UNESCAPED_UNICODE),
                            ]],
                        ],
                    ]],
                    'usageMetadata' => [
                        'promptTokenCount' => 150,
                        'candidatesTokenCount' => 45,
                    ],
                ], 200);
            }

            return Http::response([], 500);
        });

        $result = app(ClaudeCvService::class)->classifyDocument('Ahmed Al-Otaibi - Senior Software Engineer in Riyadh');

        $this->assertTrue($result['is_resume']);
        $this->assertSame('resume', $result['document_type']);
        $this->assertGreaterThanOrEqual(1, $claudeCalls);
        $this->assertSame(1, $geminiCalls);

        $this->assertDatabaseHas('ai_call_logs', [
            'provider' => 'gemini',
            'model' => 'gemini-2.5-flash',
            'operation' => 'classify_document',
        ]);
    }

    public function test_gemini_uses_generativelanguage_endpoint_for_aq_keys(): void
    {
        config(['gemini.api_key' => 'AQ.TestAiStudioKey123']);

        $capturedUrl = null;
        Http::fake(function ($request) use (&$capturedUrl) {
            $capturedUrl = $request->url();

            return Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'enhanced_description' => 'Updated job description for Laravel engineer.',
                                'suggested_keywords' => ['Laravel', 'MySQL'],
                                'responsibilities' => ['Build APIs'],
                                'requirements' => ['3+ years PHP'],
                            ]),
                        ]],
                    ],
                ]],
            ], 200);
        });

        $result = app(GeminiCvService::class)->enhanceJobDescription('Backend Engineer', 'Build APIs', 'en');

        $this->assertSame('Updated job description for Laravel engineer.', $result['enhanced_description']);
        $this->assertNotNull($capturedUrl);
        $this->assertStringStartsWith('https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent', $capturedUrl);
    }

    public function test_deepinfra_and_gemini_providers_resolve_and_unknown_provider_is_rejected(): void
    {
        config(['services.cv_ai.provider' => 'gemini']);
        $this->app->forgetInstance(CvAiProvider::class);
        $resolved = $this->app->make(CvAiProvider::class);
        $this->assertInstanceOf(CachedCvAiProvider::class, $resolved);

        config(['services.cv_ai.provider' => 'deepinfra', 'services.cv_ai.response_cache_enabled' => true]);
        $this->app->forgetInstance(CvAiProvider::class);
        $this->assertInstanceOf(CachedCvAiProvider::class, $this->app->make(CvAiProvider::class));

        config(['services.cv_ai.provider' => 'deepinfra', 'services.cv_ai.response_cache_enabled' => false]);
        $this->app->forgetInstance(CvAiProvider::class);
        $this->assertInstanceOf(DeepInfraCvService::class, $this->app->make(CvAiProvider::class));

        config(['services.cv_ai.provider' => 'unsupported-vendor']);
        $this->app->forgetInstance(CvAiProvider::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->app->make(CvAiProvider::class);
    }

    public function test_gemini_skips_thought_parts_concatenates_text_parts_and_strips_case_insensitive_json_fences(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::sequence()
                ->push([
                    'candidates' => [[
                        'finishReason' => 'STOP',
                        'content' => [
                            'parts' => [
                                ['thought' => true, 'text' => 'Internal reasoning: not JSON!'],
                                ['text' => "```JSON\n{\"enhanced_description\":\"Part 1 "],
                                ['text' => "Part 2\",\"suggested_keywords\":[\"Laravel\"],\"responsibilities\":[\"Build APIs\"],\"requirements\":[\"PHP\"]}\n```"],
                            ],
                        ],
                    ]],
                ], 200)
                ->push([
                    'candidates' => [[
                        'finishReason' => 'STOP',
                        'content' => [
                            'parts' => [
                                ['thought' => true, 'text' => 'Only thinking tokens, no answer.'],
                            ],
                        ],
                    ]],
                ], 200),
        ]);

        $service = app(GeminiCvService::class);
        $result = $service->enhanceJobDescription('Backend Engineer', 'Build APIs', 'en');

        $this->assertSame('Part 1 Part 2', $result['enhanced_description']);
        $this->assertSame(['Laravel'], $result['suggested_keywords']);

        $this->expectException(\UnexpectedValueException::class);
        $service->enhanceJobDescription('Backend Engineer', 'Build APIs', 'en');
    }
}
