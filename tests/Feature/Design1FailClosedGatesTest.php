<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VaultFile;
use App\Models\VaultFolder;
use App\Services\Jobs\GeminiJobEnricherService;
use App\Services\Pdf\GeminiPdfExtractor;
use App\Services\Subscriptions\SubscriptionGate;
use App\Services\Vault\VaultStorageService;
use App\Support\Conf;
use App\Support\ConfigurationUnavailable;
use App\Support\MalformedEnv;
use Dotenv\Repository\RepositoryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Env as LaravelEnv;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * End-to-end invariant tests for Design 1 fail-closed gates (C1, C2, C12, C13,
 * C14, B1, B2) per AGENTS.md rules 1 and 7.
 */
class Design1FailClosedGatesTest extends TestCase
{
    use RefreshDatabase;

    private const SENTINEL_SECRET = 'SENTINEL_BAD_VAL_98765';

    private ?RepositoryInterface $originalRepository = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalRepository = LaravelEnv::getRepository();
        Conf::resetLoggedKeysForTesting();
    }

    protected function tearDown(): void
    {
        $prop = new ReflectionProperty(LaravelEnv::class, 'repository');
        $prop->setValue(null, $this->originalRepository);
        $this->app['env'] = 'testing';
        Conf::resetLoggedKeysForTesting();
        parent::tearDown();
    }

    /** @return array<int, string> */
    private static function deployedEnvironments(): array
    {
        return ['production', 'staging', 'preview', 'env-'.Str::lower(Str::random(6))];
    }

    // --------------------------------------------------------- C1: RevenueCat

    public static function invalidEntitlementIdCases(): iterable
    {
        $values = [
            'null' => null,
            'empty' => '',
            'whitespace' => "  \t  ",
            'int' => 123,
            'bool' => false,
            'array' => ['pro'],
        ];

        foreach (self::deployedEnvironments() as $environment) {
            foreach ($values as $label => $value) {
                yield "{$environment}_{$label}" => [$environment, $value];
            }
        }
    }

    #[DataProvider('invalidEntitlementIdCases')]
    public function test_c1_revenuecat_webhook_fails_closed_when_entitlement_id_is_missing_or_non_string(
        string $environment,
        mixed $entitlementId,
    ): void {
        config([
            'services.revenuecat.webhook_secret' => 'whsec_test_sentinel',
            'services.revenuecat.entitlement_id' => $entitlementId,
        ]);

        $user = User::factory()->create();
        $this->app['env'] = $environment;
        Log::spy();

        $expiresAtMs = Carbon::now()->addDays(30)->getTimestampMs();
        $response = $this->postJson('/api/webhooks/revenuecat', [
            'event' => [
                'id' => 'evt_c1_'.Str::random(10),
                'type' => 'INITIAL_PURCHASE',
                'app_user_id' => (string) $user->id,
                'entitlement_ids' => ['unrelated_other_app'],
                'expiration_at_ms' => $expiresAtMs,
            ],
        ], ['Authorization' => 'Bearer whsec_test_sentinel']);

        $response->assertStatus(503);
        $this->assertFalse($user->fresh()->isPremium(), 'Unrelated entitlement must never grant when entitlement_id is invalid');
        $this->assertNull($user->fresh()->premium_until);

        Log::shouldHaveReceived('critical')
            ->withArgs(fn (string $msg, array $ctx): bool => ($ctx['configuration'] ?? null) === 'services.revenuecat.entitlement_id'
                && ($ctx['environment'] ?? null) === $environment)
            ->once();
    }

    public function test_c1_revenuecat_webhook_never_grants_unrelated_entitlement_even_without_entitlement_ids_array(): void
    {
        config([
            'services.revenuecat.webhook_secret' => 'whsec_test_sentinel',
            'services.revenuecat.entitlement_id' => '',
        ]);

        $user = User::factory()->create();
        $this->app['env'] = 'production';
        Log::spy();

        $this->postJson('/api/webhooks/revenuecat', [
            'event' => [
                'id' => 'evt_c1_noarr_'.Str::random(10),
                'type' => 'INITIAL_PURCHASE',
                'app_user_id' => (string) $user->id,
                'expiration_at_ms' => Carbon::now()->addDays(30)->getTimestampMs(),
            ],
        ], ['Authorization' => 'Bearer whsec_test_sentinel'])->assertStatus(503);

        $this->assertFalse($user->fresh()->isPremium());
    }

    // --------------------------------------------------- C2: SubscriptionGate

    public static function malformedQuotaCases(): iterable
    {
        $methods = [
            'dailyCvLimit' => 'monetization.free.daily_cv_generations',
            'dailyCvEditLimit' => 'monetization.free.daily_cv_edit_regenerations',
            'dailyAnalysisLimit' => 'monetization.free.daily_analyses',
            'freeImproverSuggestionsLimit' => 'monetization.free.cv_improver_free_suggestions',
        ];
        $badValues = [
            'alpha' => 'abc',
            'leading_zero' => '08',
            'float_string' => '1.5',
            'negative_int' => -1,
            'negative_string' => '-3',
            'empty' => '',
            'bool_false' => false,
            'array' => [],
        ];

        foreach ($methods as $method => $configKey) {
            foreach ($badValues as $label => $badValue) {
                yield "{$method}_{$label}" => [$method, $configKey, $badValue];
            }
        }
    }

    #[DataProvider('malformedQuotaCases')]
    public function test_c2_subscription_gate_malformed_free_daily_quotas_fail_closed_outside_local_testing(
        string $method,
        string $configKey,
        mixed $badValue,
    ): void {
        $gate = app(SubscriptionGate::class);
        $this->app['env'] = 'production';
        config([$configKey => $badValue]);
        Log::spy();

        try {
            $gate->{$method}();
            $this->fail("Expected HttpException(503) for {$method} with malformed {$configKey}");
        } catch (HttpException $e) {
            $this->assertSame(503, $e->getStatusCode());
        }

        Log::shouldHaveReceived('critical')->once();
    }

    public function test_c2_subscription_gate_malformed_monetization_enabled_fails_closed(): void
    {
        $gate = app(SubscriptionGate::class);
        Log::swap(\Mockery::spy(\Illuminate\Log\LogManager::class));
        foreach (self::deployedEnvironments() as $environment) {
            foreach (['maybe', '2', 2, 1.0, '', "  \t", [], 'enabled'] as $bad) {
                Conf::resetLoggedKeysForTesting();
                $this->app['env'] = $environment;
                config(['monetization.enabled' => $bad]);

                try {
                    $result = $gate->isEnforced();
                    $this->assertTrue($result, "Malformed monetization.enabled must close gate in {$environment}");
                } catch (HttpException $e) {
                    $this->assertSame(503, $e->getStatusCode());
                }
            }
        }
    }

    public function test_c2_subscription_gate_malformed_job_match_daily_limit_fails_closed(): void
    {
        $gate = app(SubscriptionGate::class);
        Log::swap(\Mockery::spy(\Illuminate\Log\LogManager::class));
        foreach (self::deployedEnvironments() as $environment) {
            foreach ([null, 0, -1, '0', '08', '1.5', 'abc', false, []] as $bad) {
                $this->app['env'] = $environment;
                config(['monetization.job_match.daily_limit' => $bad]);

                try {
                    $gate->jobMatchDailyLimit();
                    $this->fail("Expected HttpException(503) for malformed job_match.daily_limit in {$environment}");
                } catch (HttpException $e) {
                    $this->assertSame(503, $e->getStatusCode());
                }
            }
        }
    }

    // ------------------------------------------------------ C12: Sentry config

    public function test_c12_sentry_blank_numeric_and_float_keys_resolve_to_defaults_or_null_never_zero(): void
    {
        $sentryKeys = [
            'SENTRY_ORG_ID',
            'SENTRY_SAMPLE_RATE',
            'SENTRY_TRACES_SAMPLE_RATE',
            'SENTRY_PROFILES_SAMPLE_RATE',
            'SENTRY_LOG_FLUSH_THRESHOLD',
        ];

        foreach ([null, '', '   ', 'null', '(null)', 'empty', '(empty)'] as $token) {
            $store = $token === null ? [] : array_fill_keys($sentryKeys, $token);
            $config = $this->withInMemoryEnv($store, fn () => require config_path('sentry.php'));

            $this->assertNull($config['org_id'], 'Blank SENTRY_ORG_ID must be null, never 0');
            $this->assertSame(1.0, $config['sample_rate'], 'Blank SENTRY_SAMPLE_RATE must default to 1.0, never 0.0');
            $this->assertNull($config['traces_sample_rate'], 'Blank SENTRY_TRACES_SAMPLE_RATE must be null, never 0.0');
            $this->assertNull($config['profiles_sample_rate'], 'Blank SENTRY_PROFILES_SAMPLE_RATE must be null, never 0.0');
            $this->assertNull($config['log_flush_threshold'], 'Blank SENTRY_LOG_FLUSH_THRESHOLD must be null, never 0');
        }

        // Malformed values throw MalformedEnv without leaking the sentinel value.
        $malformedCases = [
            ['SENTRY_ORG_ID', 'abc'],
            ['SENTRY_ORG_ID', self::SENTINEL_SECRET],
            ['SENTRY_SAMPLE_RATE', '1.5'],
            ['SENTRY_SAMPLE_RATE', '-0.1'],
            ['SENTRY_SAMPLE_RATE', self::SENTINEL_SECRET],
            ['SENTRY_TRACES_SAMPLE_RATE', 'NaN'],
            ['SENTRY_PROFILES_SAMPLE_RATE', 'INF'],
            ['SENTRY_LOG_FLUSH_THRESHOLD', '0'],
            ['SENTRY_LOG_FLUSH_THRESHOLD', '-5'],
            ['SENTRY_LOG_FLUSH_THRESHOLD', self::SENTINEL_SECRET],
        ];

        foreach ($malformedCases as [$key, $bad]) {
            try {
                $this->withInMemoryEnv([$key => $bad], fn () => require config_path('sentry.php'));
                $this->fail("Expected MalformedEnv for {$key}");
            } catch (MalformedEnv $e) {
                $this->assertStringContainsString($key, $e->getMessage());
                $this->assertStringNotContainsString(self::SENTINEL_SECRET, $e->getMessage());
            }
        }
    }

    // ----------------------------------------- C13 + B2: GeminiPdfExtractor

    public static function invalidDailyLimitCases(): iterable
    {
        return [
            'zero' => [0],
            'negative' => [-1],
            'empty' => [''],
            'non_numeric' => ['abc'],
            'null' => [null],
            'bool_false' => [false],
            'float' => [1.5],
        ];
    }

    #[DataProvider('invalidDailyLimitCases')]
    public function test_c13_gemini_pdf_extractor_rejects_non_positive_or_invalid_daily_limit_with_zero_http_calls(mixed $limit): void
    {
        Http::fake();
        config([
            'services.pdf.gemini_fallback_enabled' => true,
            'services.pdf.gemini_daily_limit' => $limit,
            'services.pdf.gemini_max_bytes' => 1024 * 1024,
            'gemini.api_key' => 'test-key-not-real',
        ]);

        $pdfPath = $this->createTempPdf();
        try {
            $result = app(GeminiPdfExtractor::class)->extract($pdfPath);
            $this->assertNull($result);
            Http::assertNothingSent();
        } finally {
            @unlink($pdfPath);
        }
    }

    public function test_b2_gemini_pdf_extractor_fails_closed_when_cache_throws(): void
    {
        config([
            'services.pdf.gemini_fallback_enabled' => true,
            'services.pdf.gemini_daily_limit' => 50,
            'services.pdf.gemini_max_bytes' => 1024 * 1024,
            'gemini.api_key' => 'test-key-not-real',
        ]);

        $pdfPath = $this->createTempPdf();
        try {
            Http::fake();
            Cache::shouldReceive('add')->andThrow(new RuntimeException('cache down'));
            $this->assertNull(app(GeminiPdfExtractor::class)->extract($pdfPath));
            Http::assertNothingSent();
        } finally {
            @unlink($pdfPath);
        }
    }

    public function test_b2_gemini_pdf_extractor_fails_closed_when_cache_increment_returns_false(): void
    {
        config([
            'services.pdf.gemini_fallback_enabled' => true,
            'services.pdf.gemini_daily_limit' => 50,
            'services.pdf.gemini_max_bytes' => 1024 * 1024,
            'gemini.api_key' => 'test-key-not-real',
        ]);

        $pdfPath = $this->createTempPdf();
        try {
            Http::fake();
            Cache::shouldReceive('add')->andReturn(true);
            Cache::shouldReceive('increment')->andReturn(false);
            $this->assertNull(app(GeminiPdfExtractor::class)->extract($pdfPath));
            Http::assertNothingSent();
        } finally {
            @unlink($pdfPath);
        }
    }

    // ----------------------------------------- B1: GeminiJobEnricherService

    public function test_b1_gemini_job_enricher_fails_closed_when_cache_throws_in_reserve_daily_slot(): void
    {
        Http::fake();
        config([
            'gemini_jobs.enabled' => true,
            'gemini_jobs.api_key' => 'test-key-not-real',
            'gemini_jobs.daily_limit' => 25,
        ]);

        Cache::shouldReceive('add')->andThrow(new RuntimeException('redis unavailable'));

        $result = app(GeminiJobEnricherService::class)->extract(
            'Senior Software Engineer role in Riyadh with PHP and Laravel experience.'
        );

        $this->assertNull($result);
        Http::assertNothingSent();
    }

    #[DataProvider('invalidDailyLimitCases')]
    public function test_b1_gemini_job_enricher_rejects_invalid_daily_limit_with_zero_http_calls(mixed $limit): void
    {
        Http::fake();
        config([
            'gemini_jobs.enabled' => true,
            'gemini_jobs.api_key' => 'test-key-not-real',
            'gemini_jobs.daily_limit' => $limit,
        ]);

        $result = app(GeminiJobEnricherService::class)->extract(
            'Senior Software Engineer role in Riyadh with PHP and Laravel experience.'
        );

        $this->assertNull($result);
        Http::assertNothingSent();
    }

    // ----------------------------------------- C14: Document Vault config/prune

    public function test_c14_blank_vault_retention_days_stays_365_never_collapses_to_1(): void
    {
        foreach ([null, '', '   ', '(null)', 'empty'] as $blank) {
            $store = $blank === null ? [] : ['VAULT_RETENTION_DAYS' => $blank];
            $config = $this->withInMemoryEnv($store, fn () => require config_path('monetization.php'));

            $this->assertSame(365, $config['vault']['retention_days']);
        }
    }

    #[DataProvider('invalidRetentionCases')]
    public function test_c14_prune_expired_vault_files_command_fails_closed_on_invalid_retention_days(mixed $retention): void
    {
        Storage::fake('vault_local');
        config([
            'monetization.vault.disk' => 'vault_local',
            'monetization.vault.retention_days' => $retention,
            'monetization.vault.billing_grace_days' => 3,
        ]);

        $user = User::factory()->create([
            'is_premium' => false,
            'premium_until' => Carbon::now('UTC')->subDays(10),
        ]);
        $folder = VaultFolder::create([
            'user_id' => $user->id,
            'name' => 'Docs',
            'slug' => 'docs',
        ]);
        $path = "{$user->id}/test.pdf";
        Storage::disk('vault_local')->put($path, '%PDF-1.4 test');
        VaultFile::create([
            'user_id' => $user->id,
            'folder_id' => $folder->id,
            'display_name' => 'test',
            'original_filename' => 'test.pdf',
            'disk' => 'vault_local',
            'storage_path' => $path,
            'mime_type' => 'application/pdf',
            'extension' => 'pdf',
            'size_bytes' => 13,
            'sha256' => hash('sha256', '%PDF-1.4 test'),
            'source' => 'upload',
        ]);

        $failedClosed = false;
        try {
            $exitCode = Artisan::call('vault:prune-expired');
            $failedClosed = $exitCode !== 0;
        } catch (ConfigurationUnavailable) {
            $failedClosed = true;
        }

        $this->assertTrue($failedClosed, 'vault:prune-expired must fail closed when retention_days is invalid');
        $this->assertNull($user->fresh()->vault_frozen_since, 'Invalid retention must never freeze/schedule deletion');
        $this->assertNull($user->fresh()->vault_delete_after, 'Invalid retention must never set vault_delete_after');
        $this->assertTrue(Storage::disk('vault_local')->exists($path), 'Vault file must never be purged on invalid retention');
    }

    public static function invalidRetentionCases(): iterable
    {
        return [
            'zero' => [0],
            'negative' => [-5],
            'alpha' => ['abc'],
            'empty' => [''],
            'null' => [null],
            'bool_false' => [false],
            'float' => [1.5],
        ];
    }

    public function test_c14_vault_storage_allows_zero_min_free_disk_bytes_and_rejects_invalid_values(): void
    {
        Storage::fake('vault_local');
        config([
            'filesystems.disks.vault_local' => [
                'driver' => 'local',
                'root' => Storage::disk('vault_local')->path(''),
            ],
            'monetization.vault.disk' => 'vault_local',
            'monetization.vault.min_free_disk_bytes' => 0,
            'monetization.vault.max_storage_bytes' => 10 * 1024 * 1024,
            'monetization.vault.max_file_bytes' => 5 * 1024 * 1024,
            'monetization.vault.max_files' => 10,
            'monetization.vault.max_folders' => 5,
        ]);

        $user = User::factory()->create(['premium_until' => Carbon::now()->addMonth()]);
        $folder = VaultFolder::create([
            'user_id' => $user->id,
            'name' => 'Docs',
            'slug' => 'docs',
        ]);

        $pdfBytes = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";
        $file = UploadedFile::fake()->createWithContent('resume.pdf', $pdfBytes);

        // Zero floor is legitimately allowed.
        $stored = app(VaultStorageService::class)->storeFile($user, $folder, $file);
        $this->assertNotNull($stored->id);

        // Invalid min_free_disk_bytes values must fail closed.
        $this->app['env'] = 'production';
        foreach ([-1, 'abc', '', false, null] as $badFloor) {
            config(['monetization.vault.min_free_disk_bytes' => $badFloor]);
            $failed = false;
            try {
                app(VaultStorageService::class)->storeFile($user, $folder, $file);
            } catch (HttpException $e) {
                $failed = $e->getStatusCode() === 503;
            } catch (ConfigurationUnavailable) {
                $failed = true;
            }
            $this->assertTrue($failed, 'Invalid min_free_disk_bytes must fail closed for '.json_encode($badFloor));
        }
    }

    // ---------------------------------------------------------------- helpers

    private function createTempPdf(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sirati_pdf_');
        file_put_contents($path, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");

        return $path;
    }

    /** @param array<string, mixed> $values */
    private function withInMemoryEnv(array $values, callable $callback): mixed
    {
        $repo = new class($values) implements RepositoryInterface
        {
            /** @param array<string, mixed> $store */
            public function __construct(private array $store) {}

            public function has(string $name): bool
            {
                return array_key_exists($name, $this->store);
            }

            public function get(string $name): mixed
            {
                return $this->store[$name] ?? null;
            }

            public function set(string $name, string $value): bool
            {
                $this->store[$name] = $value;

                return true;
            }

            public function clear(string $name): bool
            {
                unset($this->store[$name]);

                return true;
            }
        };

        $previous = LaravelEnv::getRepository();
        $prop = new ReflectionProperty(LaravelEnv::class, 'repository');
        $prop->setValue(null, $repo);

        try {
            return $callback();
        } finally {
            $prop->setValue(null, $previous);
        }
    }
}
