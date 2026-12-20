<?php

namespace Tests\Feature;

use App\Contracts\CvAiProvider;
use App\Exceptions\AiTruncationException;
use App\Services\Ai\AiCallContext;
use App\Services\Ai\AiHttpRetry;
use App\Services\Ai\CachedCvAiProvider;
use App\Services\Ai\GenerateCvResultGuard;
use App\Services\Ai\Prompts\GenerateCvPrompt;
use App\Services\Ai\Schemas\GenerateCvSchema;
use App\Services\ClaudeCvService;
use App\Services\DeepInfraCvService;
use App\Services\GeminiCvService;
use App\Services\OpenAiCvService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use UnexpectedValueException;

class CvAiProviderResilienceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{0: class-string<CvAiProvider>}>
     */
    public static function providerDrivers(): array
    {
        return [
            OpenAiCvService::class => [OpenAiCvService::class],
            ClaudeCvService::class => [ClaudeCvService::class],
            DeepInfraCvService::class => [DeepInfraCvService::class],
            GeminiCvService::class => [GeminiCvService::class],
        ];
    }

    public function test_every_concrete_provider_is_covered_by_the_retry_and_truncation_invariants(): void
    {
        $this->assertEqualsCanonicalizing(
            array_keys(self::providerDrivers()),
            $this->concreteProviders(),
            'A new CvAiProvider driver must be added to providerDrivers() so retry, truncation, and identity coverage cannot skip it.',
        );
    }

    /**
     * @param  class-string<CvAiProvider>  $class
     */
    #[DataProvider('providerDrivers')]
    public function test_provider_records_serving_identity_on_success(string $class): void
    {
        AiCallContext::clear();
        $spec = $this->driverSpec($class);
        $this->configureDriver($class);

        Http::fake([
            $spec['url'] => Http::response($spec['success'], 200),
        ]);

        app($class)->generateCv(['full_name' => 'Retry User', 'language' => 'en']);

        [$provider, $model] = AiCallContext::pull();

        $this->assertSame($this->expectedProviderName($class), $provider);
        $this->assertNotSame('', (string) $model);
    }

    /**
     * @param  class-string<CvAiProvider>  $class
     */
    #[DataProvider('providerDrivers')]
    public function test_provider_retries_transient_http_failures_then_succeeds(string $class): void
    {
        Sleep::fake();
        $spec = $this->driverSpec($class);
        $this->configureDriver($class);

        Http::fake([
            $spec['url'] => Http::sequence()
                ->push(['error' => 'rate limited'], 429, ['Retry-After' => '0'])
                ->push($spec['success'], 200),
        ]);

        $result = app($class)->generateCv(['full_name' => 'Retry User', 'language' => 'en']);

        $this->assertSame('# Retry User', $result['cv_markdown']);
        Http::assertSentCount(2);
    }

    /**
     * @param  class-string<CvAiProvider>  $class
     */
    #[DataProvider('providerDrivers')]
    public function test_provider_retries_connection_errors_then_succeeds(string $class): void
    {
        Sleep::fake();
        $spec = $this->driverSpec($class);
        $this->configureDriver($class);
        $attempts = 0;

        Http::fake(function () use (&$attempts, $spec) {
            $attempts++;
            if ($attempts === 1) {
                throw new ConnectionException('connection reset');
            }

            return Http::response($spec['success'], 200);
        });

        $result = app($class)->generateCv(['full_name' => 'Retry User', 'language' => 'en']);

        $this->assertSame('# Retry User', $result['cv_markdown']);
        $this->assertSame(2, $attempts);
    }

    /**
     * @param  class-string<CvAiProvider>  $class
     */
    #[DataProvider('providerDrivers')]
    public function test_provider_does_not_retry_client_errors(string $class): void
    {
        Sleep::fake();
        $spec = $this->driverSpec($class);
        $this->configureDriver($class);

        Http::fake([
            $spec['url'] => Http::response(['error' => 'bad request'], 400),
        ]);

        try {
            app($class)->generateCv(['full_name' => 'Retry User', 'language' => 'en']);
            $this->fail("{$class} should throw on HTTP 400.");
        } catch (RequestException $exception) {
            $this->assertSame(400, $exception->response->status());
        }

        Http::assertSentCount(1);
    }

    /**
     * @param  class-string<CvAiProvider>  $class
     */
    #[DataProvider('providerDrivers')]
    public function test_provider_treats_truncation_as_non_retryable(string $class): void
    {
        Sleep::fake();
        $spec = $this->driverSpec($class);
        $this->configureDriver($class);

        Http::fake([
            $spec['url'] => Http::response($spec['truncated'], 200),
        ]);

        try {
            app($class)->generateCv(['full_name' => 'Long User', 'language' => 'en']);
            $this->fail("{$class} should throw AiTruncationException.");
        } catch (AiTruncationException $exception) {
            $this->assertStringStartsWith(AiTruncationException::CODE, $exception->getMessage());
            $this->assertStringContainsString('too long', $exception->getMessage());
            $this->assertStringContainsString('أطول', $exception->getMessage());
        }

        Http::assertSentCount(1);
    }

    /**
     * Live Llama replies sometimes echo the input payload as a JSON list.
     *
     * @param  class-string<CvAiProvider>  $class
     */
    #[DataProvider('providerDrivers')]
    public function test_provider_rejects_reply_without_cv_markdown(string $class): void
    {
        $spec = $this->driverSpec($class);
        $this->configureDriver($class);
        $echo = json_encode([['full_name' => 'Echo User', 'language' => 'en']], JSON_THROW_ON_ERROR);

        Http::fake([
            $spec['url'] => Http::response($this->withContent($class, $spec['success'], $echo), 200),
        ]);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('no cv_markdown');

        app($class)->generateCv(['full_name' => 'Echo User', 'language' => 'en']);
    }

    public function test_deepinfra_reply_without_cv_markdown_falls_back_to_openai(): void
    {
        $this->configureDriver(DeepInfraCvService::class);
        config([
            'services.openai.api_key' => 'test-openai-key',
            'services.openai.model' => 'gpt-4.1-mini',
            'services.openai.base_url' => 'https://api.openai.com/v1',
        ]);
        $deepInfra = $this->driverSpec(DeepInfraCvService::class);
        $openAi = $this->driverSpec(OpenAiCvService::class);

        Http::fake([
            $deepInfra['url'] => Http::response($this->withContent(DeepInfraCvService::class, $deepInfra['success'], '[{"full_name":"Echo User"}]'), 200),
            $openAi['url'] => Http::response($openAi['success'], 200),
        ]);

        $output = app(DeepInfraCvService::class)->generateCv(['full_name' => 'Echo User', 'language' => 'en']);

        $this->assertSame('# Retry User', $output['cv_markdown']);
        Http::assertSentCount(2);
    }

    /**
     * @param  class-string<CvAiProvider>  $class
     */
    #[DataProvider('providerDrivers')]
    public function test_provider_generate_cv_enforces_token_diet_prompt_and_http2_transport(string $class): void
    {
        $spec = $this->driverSpec($class);
        $this->configureDriver($class);

        Http::fake([
            $spec['url'] => Http::response($spec['success'], 200),
        ]);

        app($class)->generateCv([
            'full_name' => 'Diet User',
            'target_job_title' => 'Backend Engineer',
            'language' => 'en',
        ]);

        Http::assertSent(function ($request) use ($class): bool {
            $payload = $request->data();
            if ($class === ClaudeCvService::class) {
                $system = is_string($payload['system'] ?? null) ? $payload['system'] : '';
                $user = (string) ($payload['messages'][0]['content'] ?? '');
            } elseif ($class === GeminiCvService::class) {
                $system = (string) ($payload['systemInstruction']['parts'][0]['text'] ?? '');
                $user = (string) ($payload['contents'][0]['parts'][0]['text'] ?? '');
            } else {
                $system = (string) ($payload['messages'][0]['content'] ?? '');
                $user = (string) ($payload['messages'][1]['content'] ?? '');
            }

            $maxItems = GenerateCvPrompt::MAX_AUXILIARY_ITEMS;
            $maxWords = GenerateCvPrompt::MAX_AUXILIARY_WORDS;
            $maxHeadline = GenerateCvPrompt::MAX_HEADLINE_WORDS;

            $this->assertStringContainsString("<= {$maxHeadline} words", $system);
            $this->assertStringContainsString("at most {$maxItems} short, high-signal items of <= {$maxWords} words", $system);
            $this->assertStringContainsString('punchy 1-line ATS achievements based strictly on user-provided facts', $system);

            $this->assertStringContainsString("headline (string): concise target role headline (<= {$maxHeadline} words)", $user);
            $this->assertStringContainsString("ats_notes (array of strings): at most {$maxItems} short, high-signal items (<= {$maxWords} words each); [] when none", $user);
            $this->assertStringContainsString("missing_information (array of strings): at most {$maxItems} short missing-fact items (<= {$maxWords} words each); [] when none", $user);

            if (AiHttpRetry::supportsHttp2()) {
                $this->assertSame('2.0', $request->toPsrRequest()->getProtocolVersion());
            }

            return true;
        });
    }

    public function test_generate_cv_schema_and_guard_preserve_contract_and_cap_auxiliary_lists(): void
    {
        $this->assertGreaterThanOrEqual(14, (int) CachedCvAiProvider::PROMPT_VERSION);

        $schema = GenerateCvSchema::schema();
        $this->assertSame(
            ['cv_markdown', 'headline', 'ats_notes', 'missing_information'],
            $schema['required'],
        );

        $guard = new GenerateCvResultGuard;

        for ($n = 0; $n <= 8; $n++) {
            $notes = [];
            $missing = [];
            for ($i = 1; $i <= $n; $i++) {
                $notes[] = "  Note {$i}  ";
                $missing[] = "  Missing {$i}  ";
            }

            $enforced = $guard->enforce([
                'cv_markdown' => "# Candidate {$n}\n\n## Professional Summary\nconcise summary.",
                'headline' => "  Senior Engineer {$n}  ",
                'ats_notes' => ['', '   ', ...$notes, null, ['nested']],
                'missing_information' => [...$missing, ''],
            ], 'TestProvider');

            $expectedCount = min($n, GenerateCvPrompt::MAX_AUXILIARY_ITEMS);
            $this->assertCount($expectedCount, $enforced['ats_notes']);
            $this->assertCount($expectedCount, $enforced['missing_information']);
            $this->assertSame("Senior Engineer {$n}", $enforced['headline']);

            for ($i = 0; $i < $expectedCount; $i++) {
                $idx = $i + 1;
                $this->assertSame("Note {$idx}", $enforced['ats_notes'][$i]);
                $this->assertSame("Missing {$idx}", $enforced['missing_information'][$i]);
            }
        }
    }

    /**
     * @param  class-string<CvAiProvider>  $class
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    private function withContent(string $class, array $response, string $content): array
    {
        if ($class === ClaudeCvService::class) {
            $response['content'][0]['text'] = $content;
        } elseif ($class === GeminiCvService::class) {
            $response['candidates'][0]['content']['parts'][0]['text'] = $content;
        } else {
            $response['choices'][0]['message']['content'] = $content;
        }

        return $response;
    }

    /**
     * @return list<class-string<CvAiProvider>>
     */
    private function concreteProviders(): array
    {
        $found = [];

        foreach ([app_path('Services'), app_path('Services/Ai')] as $dir) {
            foreach (glob($dir.DIRECTORY_SEPARATOR.'*.php') ?: [] as $file) {
                $relative = substr($file, strlen(app_path()) + 1);
                $class = 'App\\'.str_replace(['/', '\\'], '\\', substr($relative, 0, -4));
                if (! class_exists($class) || ! is_subclass_of($class, CvAiProvider::class)) {
                    continue;
                }
                if ($class === CachedCvAiProvider::class) {
                    continue;
                }
                $found[] = $class;
            }
        }

        sort($found);

        return $found;
    }

    /**
     * @param  class-string<CvAiProvider>  $class
     */
    private function expectedProviderName(string $class): string
    {
        return match ($class) {
            OpenAiCvService::class => 'openai',
            ClaudeCvService::class => 'anthropic',
            DeepInfraCvService::class => 'deepinfra',
            GeminiCvService::class => 'gemini',
            default => $this->fail("No identity fixture for {$class}."),
        };
    }

    /**
     * @param  class-string<CvAiProvider>  $class
     */
    private function configureDriver(string $class): void
    {
        config([
            'services.cv_ai.response_cache_enabled' => false,
            'services.deepinfra.api_key' => '',
            'services.openai.api_key' => '',
            'services.anthropic.api_key' => '',
            'gemini.api_key' => '',
        ]);

        match ($class) {
            OpenAiCvService::class => config([
                'services.openai.api_key' => 'test-openai-key',
                'services.openai.model' => 'gpt-4.1-mini',
                'services.openai.base_url' => 'https://api.openai.com/v1',
            ]),
            ClaudeCvService::class => config([
                'services.anthropic.api_key' => 'test-anthropic-key',
                'services.anthropic.model' => 'claude-haiku-4-5',
                'services.anthropic.base_url' => 'https://api.anthropic.com/v1',
            ]),
            DeepInfraCvService::class => config([
                'services.deepinfra.api_key' => 'test-deepinfra-key',
                'services.deepinfra.model' => 'Qwen/Qwen2.5-72B-Instruct',
                'services.deepinfra.model_en' => 'meta-llama/Llama-3.3-70B-Instruct-Turbo',
                'services.deepinfra.base_url' => 'https://api.deepinfra.com/v1/openai',
            ]),
            GeminiCvService::class => config([
                'gemini.api_key' => 'AIza-test-gemini-key',
                'gemini.model' => 'gemini-2.5-flash',
                'gemini.base_url' => '',
            ]),
            default => $this->fail("No configuration fixture for {$class}."),
        };
    }

    /**
     * @param  class-string<CvAiProvider>  $class
     * @return array{url: string, success: array<string, mixed>, truncated: array<string, mixed>}
     */
    private function driverSpec(string $class): array
    {
        $body = [
            'cv_markdown' => '# Retry User',
            'headline' => 'Engineer',
            'ats_notes' => [],
            'missing_information' => [],
        ];
        $encoded = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return match ($class) {
            OpenAiCvService::class, DeepInfraCvService::class => [
                'url' => $class === OpenAiCvService::class
                    ? 'https://api.openai.com/v1/chat/completions'
                    : 'https://api.deepinfra.com/v1/openai/chat/completions',
                'success' => [
                    'choices' => [[
                        'finish_reason' => 'stop',
                        'message' => ['content' => $encoded],
                    ]],
                    'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 10],
                ],
                'truncated' => [
                    'choices' => [[
                        'finish_reason' => 'length',
                        'message' => ['content' => '{"cv_markdown":"partial'],
                    ]],
                    'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 4096],
                ],
            ],
            ClaudeCvService::class => [
                'url' => 'https://api.anthropic.com/v1/messages',
                'success' => [
                    'stop_reason' => 'end_turn',
                    'content' => [['type' => 'text', 'text' => $encoded]],
                    'usage' => ['input_tokens' => 10, 'output_tokens' => 10],
                ],
                'truncated' => [
                    'stop_reason' => 'max_tokens',
                    'content' => [['type' => 'text', 'text' => '{"cv_markdown":"partial']],
                    'usage' => ['input_tokens' => 10, 'output_tokens' => 4096],
                ],
            ],
            GeminiCvService::class => [
                'url' => 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent',
                'success' => [
                    'candidates' => [[
                        'finishReason' => 'STOP',
                        'content' => ['parts' => [['text' => $encoded]]],
                    ]],
                    'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 10],
                ],
                'truncated' => [
                    'candidates' => [[
                        'finishReason' => 'MAX_TOKENS',
                        'content' => ['parts' => [['text' => '{"cv_markdown":"partial']]],
                    ]],
                    'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 4096],
                ],
            ],
            default => $this->fail("No HTTP fixture for {$class}."),
        };
    }
}
