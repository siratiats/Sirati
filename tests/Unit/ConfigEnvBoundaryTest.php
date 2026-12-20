<?php

namespace Tests\Unit;

use App\Support\Conf;
use App\Support\ConfigurationUnavailable;
use App\Support\Env;
use App\Support\FailClosed;
use App\Support\MalformedEnv;
use Dotenv\Repository\RepositoryInterface;
use Illuminate\Support\Env as LaravelEnv;
use Illuminate\Support\Facades\Log;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionProperty;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Structural CI gate and invariant suite for the Design 1 typed config/env
 * boundary (App\Support\Env, App\Support\Conf, App\Support\FailClosed).
 *
 * Uses PHP's real tokenizer (token_get_all) — never regexes — per AGENTS.md rule 3.
 */
class ConfigEnvBoundaryTest extends TestCase
{
    private const SENTINEL_SECRET = 'SENTINEL_BAD_VAL_98765';

    /** @var array<int, string> */
    private const BLANK_TOKENS = [
        '',
        '   ',
        "\t\r\n",
        'null',
        'NULL',
        'Null',
        '(null)',
        '(NULL)',
        'empty',
        'EMPTY',
        '(empty)',
        '(EMPTY)',
    ];

    /**
     * Pre-existing legacy raw env() calls outside Design 1 scope.
     * Any NEW raw env() call in app/, routes/, database/, or bootstrap/ fails CI.
     *
     * @var array<string, array<int, string>>
     */
    private const LEGACY_RUNTIME_ENV_BASELINE = [];

    private ?RepositoryInterface $originalRepository = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalRepository = LaravelEnv::getRepository();
        Conf::resetLoggedKeysForTesting();
    }

    protected function tearDown(): void
    {
        $this->restoreEnvRepository($this->originalRepository);
        $this->app['env'] = 'testing';
        Conf::resetLoggedKeysForTesting();
        parent::tearDown();
    }

    // --------------------------------------------------------- App\Support\Env

    public function test_env_raw_returns_exact_repository_value_without_coercion(): void
    {
        $this->withInMemoryEnv([
            'RAW_EMPTY' => '',
            'RAW_FALSE' => 'false',
            'RAW_NULL_TOKEN' => '(null)',
            'RAW_INT_STR' => '42',
            'RAW_NON_STR' => false,
        ], function (): void {
            $this->assertNull(Env::raw('RAW_MISSING'));
            $this->assertSame('', Env::raw('RAW_EMPTY'));
            $this->assertSame('false', Env::raw('RAW_FALSE'));
            $this->assertSame('(null)', Env::raw('RAW_NULL_TOKEN'));
            $this->assertSame('42', Env::raw('RAW_INT_STR'));
            $this->assertFalse(Env::raw('RAW_NON_STR'));
        });
    }

    public function test_env_string_and_string_or_default_invariants(): void
    {
        foreach ([null, ...self::BLANK_TOKENS] as $blank) {
            $values = $blank === null ? [] : ['STR_KEY' => $blank];
            $this->withInMemoryEnv($values, function (): void {
                $this->assertNull(Env::string('STR_KEY'));
                $this->assertSame('fallback', Env::stringOrDefault('STR_KEY', 'fallback'));
            });
        }

        $this->withInMemoryEnv(['STR_KEY' => '  hello-world  '], function (): void {
            $this->assertSame('hello-world', Env::string('STR_KEY'));
            $this->assertSame('hello-world', Env::stringOrDefault('STR_KEY', 'fallback'));
        });

        foreach ([false, true, 123, 4.5, ['a']] as $bad) {
            $this->withInMemoryEnv(['STR_KEY' => $bad], function (): void {
                $this->assertMalformedWithoutLeak('STR_KEY', fn () => Env::string('STR_KEY'));
                $this->assertMalformedWithoutLeak('STR_KEY', fn () => Env::stringOrDefault('STR_KEY', 'fallback'));
            });
        }
    }

    public function test_env_positive_int_and_nullable_positive_int_invariants(): void
    {
        foreach ([null, ...self::BLANK_TOKENS] as $blank) {
            $values = $blank === null ? [] : ['POS_KEY' => $blank];
            $this->withInMemoryEnv($values, function (): void {
                $this->assertNull(Env::nullablePositiveInt('POS_KEY'));
                $this->assertSame(7, Env::positiveInt('POS_KEY', 7));
            });
        }

        foreach (['1' => 1, '42' => 42, '  365  ' => 365, (string) PHP_INT_MAX => PHP_INT_MAX] as $raw => $expected) {
            $this->withInMemoryEnv(['POS_KEY' => (string) $raw], function () use ($expected): void {
                $this->assertSame($expected, Env::nullablePositiveInt('POS_KEY'));
                $this->assertSame($expected, Env::positiveInt('POS_KEY', 99));
            });
        }

        $malformed = [
            '0',
            '-0',
            '-1',
            '08',
            '01',
            '+1',
            '1.0',
            '1.5',
            '1_000',
            '1e2',
            'abc',
            '99999999999999999999999999999',
            self::SENTINEL_SECRET,
            false,
            true,
            10,
            ['10'],
        ];

        foreach ($malformed as $bad) {
            $this->withInMemoryEnv(['POS_KEY' => $bad], function (): void {
                $this->assertMalformedWithoutLeak('POS_KEY', fn () => Env::nullablePositiveInt('POS_KEY'));
                $this->assertMalformedWithoutLeak('POS_KEY', fn () => Env::positiveInt('POS_KEY', 7));
            });
        }
    }

    public function test_env_nullable_int_invariants(): void
    {
        foreach ([null, ...self::BLANK_TOKENS] as $blank) {
            $values = $blank === null ? [] : ['INT_KEY' => $blank];
            $this->withInMemoryEnv($values, function (): void {
                $this->assertNull(Env::nullableInt('INT_KEY'));
            });
        }

        foreach (['0' => 0, '  0  ' => 0, '1' => 1, '365' => 365, (string) PHP_INT_MAX => PHP_INT_MAX] as $raw => $expected) {
            $this->withInMemoryEnv(['INT_KEY' => (string) $raw], function () use ($expected): void {
                $this->assertSame($expected, Env::nullableInt('INT_KEY'));
            });
        }

        $malformed = [
            '00',
            '08',
            '-0',
            '-1',
            '+0',
            '+1',
            '1.0',
            '1.5',
            '1_000',
            'abc',
            '99999999999999999999999999999',
            self::SENTINEL_SECRET,
            false,
            true,
            0,
            ['0'],
        ];

        foreach ($malformed as $bad) {
            $this->withInMemoryEnv(['INT_KEY' => $bad], function (): void {
                $this->assertMalformedWithoutLeak('INT_KEY', fn () => Env::nullableInt('INT_KEY'));
            });
        }
    }

    public function test_env_nullable_bool_invariants(): void
    {
        foreach ([null, ...self::BLANK_TOKENS] as $blank) {
            $values = $blank === null ? [] : ['BOOL_KEY' => $blank];
            $this->withInMemoryEnv($values, function (): void {
                $this->assertNull(Env::nullableBool('BOOL_KEY'));
            });
        }

        foreach (['1', 'true', 'TRUE', 'True', 'on', 'ON', 'yes', 'YES', '  true  '] as $truthy) {
            $this->withInMemoryEnv(['BOOL_KEY' => $truthy], function (): void {
                $this->assertTrue(Env::nullableBool('BOOL_KEY'));
            });
        }

        foreach (['0', 'false', 'FALSE', 'False', 'off', 'OFF', 'no', 'NO', '  false  '] as $falsy) {
            $this->withInMemoryEnv(['BOOL_KEY' => $falsy], function (): void {
                $this->assertFalse(Env::nullableBool('BOOL_KEY'));
            });
        }

        foreach (['2', '-1', 'maybe', 'notabool', 'y', 'n', 'enabled', self::SENTINEL_SECRET, true, false, 1, 0, []] as $bad) {
            $this->withInMemoryEnv(['BOOL_KEY' => $bad], function (): void {
                $this->assertMalformedWithoutLeak('BOOL_KEY', fn () => Env::nullableBool('BOOL_KEY'));
            });
        }
    }

    public function test_env_nullable_float_invariants(): void
    {
        foreach ([null, ...self::BLANK_TOKENS] as $blank) {
            $values = $blank === null ? [] : ['FLT_KEY' => $blank];
            $this->withInMemoryEnv($values, function (): void {
                $this->assertNull(Env::nullableFloat('FLT_KEY', 0.0, 1.0));
            });
        }

        foreach (['0' => 0.0, '0.0' => 0.0, '0.25' => 0.25, '1' => 1.0, '1.0' => 1.0, '  0.5  ' => 0.5] as $raw => $expected) {
            $this->withInMemoryEnv(['FLT_KEY' => (string) $raw], function () use ($expected): void {
                $this->assertSame($expected, Env::nullableFloat('FLT_KEY', 0.0, 1.0));
            });
        }

        $this->withInMemoryEnv(['FLT_KEY' => '-2.5'], function (): void {
            $this->assertSame(-2.5, Env::nullableFloat('FLT_KEY'));
        });

        $malformed = [
            'abc',
            'NaN',
            'nan',
            'INF',
            '-INF',
            'Infinity',
            '1e2',
            '1e999',
            '1.2.3',
            '.5',
            '5.',
            '+0.5',
            '1.5',
            '-0.01',
            '9'.str_repeat('9', 400),
            self::SENTINEL_SECRET,
            false,
            true,
            0.5,
            [],
        ];

        foreach ($malformed as $bad) {
            $this->withInMemoryEnv(['FLT_KEY' => $bad], function (): void {
                $this->assertMalformedWithoutLeak('FLT_KEY', fn () => Env::nullableFloat('FLT_KEY', 0.0, 1.0));
            });
        }
    }

    public function test_malformed_env_exception_never_leaks_value(): void
    {
        $ex = MalformedEnv::forKey('TEST_SECRET_KEY');
        $this->assertStringContainsString('TEST_SECRET_KEY', $ex->getMessage());
        $this->assertStringNotContainsString(self::SENTINEL_SECRET, $ex->getMessage());

        $this->withInMemoryEnv(['TEST_SECRET_KEY' => self::SENTINEL_SECRET], function (): void {
            $this->assertMalformedWithoutLeak('TEST_SECRET_KEY', fn () => Env::positiveInt('TEST_SECRET_KEY', 1));
            $this->assertMalformedWithoutLeak('TEST_SECRET_KEY', fn () => Env::nullableInt('TEST_SECRET_KEY'));
            $this->assertMalformedWithoutLeak('TEST_SECRET_KEY', fn () => Env::nullableBool('TEST_SECRET_KEY'));
            $this->assertMalformedWithoutLeak('TEST_SECRET_KEY', fn () => Env::nullableFloat('TEST_SECRET_KEY'));
        });
    }

    // -------------------------------------------------------- App\Support\Conf

    public function test_conf_required_string_invariants(): void
    {
        config(['_test_conf.req' => '  value  ']);
        $this->assertSame('value', Conf::requiredString('_test_conf.req', 'Test', 'TEST_REQ'));

        foreach ([null, '', '   ', false, 123, ['a']] as $bad) {
            $this->app['env'] = 'production';
            config(['_test_conf.req' => $bad]);
            Log::swap(\Mockery::spy(\Illuminate\Log\LogManager::class));

            $this->assertUnavailable503(
                fn () => Conf::requiredString('_test_conf.req', 'Test', 'TEST_REQ'),
                'TEST_REQ',
            );
        }
    }

    public function test_conf_positive_int_invariants(): void
    {
        config(['_test_conf.pos' => 15]);
        $this->assertSame(15, Conf::positiveInt('_test_conf.pos', 'Test', 'TEST_POS'));

        foreach ([null, 0, -1, '15', 1.5, true, []] as $bad) {
            $this->app['env'] = 'production';
            config(['_test_conf.pos' => $bad]);
            Log::swap(\Mockery::spy(\Illuminate\Log\LogManager::class));

            $this->assertUnavailable503(
                fn () => Conf::positiveInt('_test_conf.pos', 'Test', 'TEST_POS'),
                'TEST_POS',
            );
        }
    }

    public function test_conf_quota_invariants(): void
    {
        // Valid non-negative ints always pass (including 0).
        foreach ([0, 1, 50] as $valid) {
            config(['_test_conf.quota' => $valid]);
            $this->assertSame($valid, Conf::quota('_test_conf.quota', 'Test', 'TEST_QUOTA'));
        }

        // Null returns null in local/testing.
        config(['_test_conf.quota' => null]);
        foreach (['local', 'testing'] as $env) {
            $this->app['env'] = $env;
            Log::swap(\Mockery::spy(\Illuminate\Log\LogManager::class));
            $this->assertNull(Conf::quota('_test_conf.quota', 'Test', 'TEST_QUOTA'));
            Log::shouldNotHaveReceived('critical');
        }

        // Null logs critical once per key and returns 0 outside local/testing.
        Conf::resetLoggedKeysForTesting();
        $this->app['env'] = 'production';
        Log::swap(\Mockery::spy(\Illuminate\Log\LogManager::class));
        $this->assertSame(0, Conf::quota('_test_conf.quota', 'Test', 'TEST_QUOTA'));
        $this->assertSame(0, Conf::quota('_test_conf.quota', 'Test', 'TEST_QUOTA'));
        Log::shouldHaveReceived('critical')
            ->withArgs(fn (string $msg, array $ctx): bool => ($ctx['configuration'] ?? null) === 'TEST_QUOTA')
            ->once();

        // Malformed or negative values fail closed with 503.
        foreach ([-1, '5', '', 'abc', false, 1.5, []] as $bad) {
            $this->app['env'] = 'production';
            config(['_test_conf.quota' => $bad]);
            Log::swap(\Mockery::spy(\Illuminate\Log\LogManager::class));

            $this->assertUnavailable503(
                fn () => Conf::quota('_test_conf.quota', 'Test', 'TEST_QUOTA'),
                'TEST_QUOTA',
            );
        }
    }

    public function test_conf_switch_invariants(): void
    {
        foreach ([true, false] as $valid) {
            config(['_test_conf.sw' => $valid]);
            $this->assertSame($valid, Conf::switch('_test_conf.sw', 'Test', 'TEST_SW', true));
            $this->assertSame($valid, Conf::switch('_test_conf.sw', 'Test', 'TEST_SW', false));
        }

        // Null returns !$closed in local/testing.
        config(['_test_conf.sw' => null]);
        foreach (['local', 'testing'] as $env) {
            $this->app['env'] = $env;
            Log::swap(\Mockery::spy(\Illuminate\Log\LogManager::class));
            $this->assertFalse(Conf::switch('_test_conf.sw', 'Test', 'TEST_SW', true));
            $this->assertTrue(Conf::switch('_test_conf.sw', 'Test', 'TEST_SW', false));
            Log::shouldNotHaveReceived('critical');
        }

        // Null returns $closed and logs critical once per key outside local/testing.
        Conf::resetLoggedKeysForTesting();
        $this->app['env'] = 'production';
        Log::swap(\Mockery::spy(\Illuminate\Log\LogManager::class));
        $this->assertTrue(Conf::switch('_test_conf.sw', 'Test', 'TEST_SW', true));
        $this->assertTrue(Conf::switch('_test_conf.sw', 'Test', 'TEST_SW', true));
        $this->assertFalse(Conf::switch('_test_conf.sw', 'Test', 'TEST_SW', false));
        Log::shouldHaveReceived('critical')
            ->withArgs(fn (string $msg, array $ctx): bool => ($ctx['configuration'] ?? null) === 'TEST_SW')
            ->once();

        // Malformed non-bool values fail closed with 503.
        foreach (['true', 'false', '1', 1, 0, '', []] as $bad) {
            $this->app['env'] = 'production';
            config(['_test_conf.sw' => $bad]);
            Log::swap(\Mockery::spy(\Illuminate\Log\LogManager::class));

            $this->assertUnavailable503(
                fn () => Conf::switch('_test_conf.sw', 'Test', 'TEST_SW', true),
                'TEST_SW',
            );
        }
    }

    public function test_fail_closed_unavailable_for_console_throws_configuration_unavailable(): void
    {
        $this->app['env'] = 'production';
        Log::spy();

        try {
            FailClosed::unavailableForConsole('Vault prune', 'VAULT_RETENTION_DAYS');
            $this->fail('Expected ConfigurationUnavailable to be thrown.');
        } catch (ConfigurationUnavailable $e) {
            $this->assertStringContainsString('VAULT_RETENTION_DAYS', $e->getMessage());
            $this->assertStringNotContainsString(self::SENTINEL_SECRET, $e->getMessage());
        }

        Log::shouldHaveReceived('critical')
            ->withArgs(fn (string $msg, array $ctx): bool => ($ctx['configuration'] ?? null) === 'VAULT_RETENTION_DAYS'
                && ($ctx['environment'] ?? null) === 'production')
            ->once();
    }

    // ------------------------------------------- token_get_all config/runtime lint

    public function test_config_files_contain_no_unallowlisted_raw_env_calls_and_no_closures(): void
    {
        /** @var array<string, array<int, string>> $allowlist */
        $allowlist = require base_path('tests/config-env-allowlist.php');
        $violations = [];
        $discoveredRaw = [];
        $migratedKeys = [];

        foreach ($this->configFiles() as $relativePath => $absPath) {
            $scan = $this->scanPhpFile($absPath);

            foreach ($scan['closures'] as $line) {
                $violations[] = "{$relativePath}:L{$line} contains closure/function (breaks config:cache)";
            }

            $allowedForFile = $allowlist[$relativePath] ?? [];
            foreach ($scan['raw_env'] as [$line, $key]) {
                $discoveredRaw[$relativePath][] = $key;
                if (! in_array($key, $allowedForFile, true)) {
                    $violations[] = "{$relativePath}:L{$line} raw env('{$key}') is not in tests/config-env-allowlist.php";
                }
            }

            foreach ($scan['env_helper'] as [$method, $key, $line]) {
                $migratedKeys[$relativePath][] = $key;
                if (in_array($key, $allowedForFile, true)) {
                    $violations[] = "{$relativePath}:L{$line} migrated key '{$key}' (Env::{$method}) must be removed from tests/config-env-allowlist.php";
                }
            }
        }

        // Ensure allowlist stays tight: no stale files or keys.
        foreach ($allowlist as $relativePath => $allowedKeys) {
            $actualKeys = array_unique($discoveredRaw[$relativePath] ?? []);
            foreach ($allowedKeys as $key) {
                if (! in_array($key, $actualKeys, true)) {
                    $violations[] = "Stale allowlist entry: {$relativePath} => '{$key}' is no longer read via raw env()";
                }
            }
        }

        $this->assertSame([], $violations, "Config env/cache lint violations:\n".implode("\n", $violations));
    }

    public function test_runtime_code_contains_no_new_raw_env_calls(): void
    {
        $violations = [];
        $discovered = [];

        foreach (['app', 'routes', 'database', 'bootstrap'] as $dir) {
            $absDir = base_path($dir);
            if (! is_dir($absDir)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($absDir));
            foreach ($iterator as $fileInfo) {
                if (! $fileInfo->isFile() || $fileInfo->getExtension() !== 'php') {
                    continue;
                }

                $absPath = str_replace('\\', '/', $fileInfo->getPathname());
                $basePrefix = rtrim(str_replace('\\', '/', base_path()), '/').'/';
                $relativePath = str_starts_with($absPath, $basePrefix)
                    ? substr($absPath, strlen($basePrefix))
                    : $absPath;
                $scan = $this->scanPhpFile($absPath);

                foreach ($scan['raw_env'] as [$line, $key]) {
                    $discovered[$relativePath][] = $key;
                    $allowed = self::LEGACY_RUNTIME_ENV_BASELINE[$relativePath] ?? [];
                    if (! in_array($key, $allowed, true)) {
                        $violations[] = "{$relativePath}:L{$line} raw env('{$key}') in runtime code";
                    }
                }
            }
        }

        // Keep legacy baseline tight so fixed files cannot leave stale exemptions.
        foreach (self::LEGACY_RUNTIME_ENV_BASELINE as $relativePath => $keys) {
            $actual = array_unique($discovered[$relativePath] ?? []);
            foreach ($keys as $key) {
                if (! in_array($key, $actual, true)) {
                    $violations[] = "Stale runtime baseline entry: {$relativePath} => '{$key}'";
                }
            }
        }

        $this->assertSame([], $violations, "Runtime raw env() violations:\n".implode("\n", $violations));
    }

    // ----------------------------------------- token_get_all driven env matrix

    public function test_every_config_env_helper_call_satisfies_blank_and_malformed_matrix(): void
    {
        $manifest = $this->discoverEnvHelperCalls();
        $this->assertNotEmpty($manifest, 'Expected token_get_all to discover App\Support\Env calls in config/*.php.');

        foreach ($manifest as $entry) {
            ['file' => $file, 'method' => $method, 'key' => $key, 'args' => $args] = $entry;
            $this->assertNotSame('<DYNAMIC>', $key, "{$file} calls Env::{$method}() with a non-literal key");

            // Baseline with key unset.
            $unsetResult = $this->withInMemoryEnv([], fn () => $this->invokeEnvHelper($method, $key, $args));

            // Every blank/null token must equal unset identically.
            foreach (self::BLANK_TOKENS as $blank) {
                $blankResult = $this->withInMemoryEnv(
                    [$key => $blank],
                    fn () => $this->invokeEnvHelper($method, $key, $args),
                );
                $this->assertSame(
                    $unsetResult,
                    $blankResult,
                    "{$file}: Env::{$method}('{$key}') differed for blank token ".json_encode($blank),
                );
            }

            // Type-specific boundary and malformed checks.
            if (in_array($method, ['positiveInt', 'nullablePositiveInt'], true)) {
                foreach (['0', '-1', '08', '1.5', 'abc', self::SENTINEL_SECRET] as $bad) {
                    $this->withInMemoryEnv([$key => $bad], function () use ($method, $key, $args): void {
                        $this->assertMalformedWithoutLeak($key, fn () => $this->invokeEnvHelper($method, $key, $args));
                    });
                }
            } elseif ($method === 'nullableInt') {
                $zeroResult = $this->withInMemoryEnv([$key => '0'], fn () => $this->invokeEnvHelper($method, $key, $args));
                $this->assertSame(0, $zeroResult, "{$file}: Env::nullableInt('{$key}') must accept '0'");

                foreach (['-1', '08', '1.5', 'abc', self::SENTINEL_SECRET] as $bad) {
                    $this->withInMemoryEnv([$key => $bad], function () use ($method, $key, $args): void {
                        $this->assertMalformedWithoutLeak($key, fn () => $this->invokeEnvHelper($method, $key, $args));
                    });
                }
            } elseif ($method === 'nullableBool') {
                foreach (['notabool', '2', '-1', self::SENTINEL_SECRET] as $bad) {
                    $this->withInMemoryEnv([$key => $bad], function () use ($method, $key, $args): void {
                        $this->assertMalformedWithoutLeak($key, fn () => $this->invokeEnvHelper($method, $key, $args));
                    });
                }
            } elseif ($method === 'nullableFloat') {
                $malformed = ['abc', 'NaN', 'INF', '-INF', '1e999', '1.5.2', self::SENTINEL_SECRET];
                if (isset($args[0], $args[1]) && is_numeric($args[0]) && is_numeric($args[1])) {
                    $malformed[] = (string) (((float) $args[0]) - 0.1);
                    $malformed[] = (string) (((float) $args[1]) + 0.1);
                }

                foreach ($malformed as $bad) {
                    $this->withInMemoryEnv([$key => $bad], function () use ($method, $key, $args): void {
                        $this->assertMalformedWithoutLeak($key, fn () => $this->invokeEnvHelper($method, $key, $args));
                    });
                }
            } elseif (in_array($method, ['string', 'stringOrDefault'], true)) {
                $this->withInMemoryEnv([$key => false], function () use ($method, $key, $args): void {
                    $this->assertMalformedWithoutLeak($key, fn () => $this->invokeEnvHelper($method, $key, $args));
                });
            }
        }
    }

    public function test_whole_config_files_are_identical_when_manifest_keys_are_unset_vs_empty_string(): void
    {
        $manifestByFile = [];
        foreach ($this->discoverEnvHelperCalls() as $entry) {
            $manifestByFile[$entry['file']][] = $entry['key'];
        }

        foreach (['config/monetization.php', 'config/services.php', 'config/sentry.php'] as $relativePath) {
            $keys = array_values(array_unique($manifestByFile[$relativePath] ?? []));
            $this->assertNotEmpty($keys, "Expected Env::* manifest keys in {$relativePath}");

            $absPath = base_path($relativePath);
            $whenUnset = $this->withInMemoryEnv([], fn () => require $absPath);
            $whenEmpty = $this->withInMemoryEnv(
                array_fill_keys($keys, ''),
                fn () => require $absPath,
            );

            $this->assertSame(
                $whenUnset,
                $whenEmpty,
                "{$relativePath} produced different config arrays when manifest keys were unset vs ''",
            );
        }
    }

    // ----------------------------------------------------------------- helpers

    /** @return array<string, string> */
    private function configFiles(): array
    {
        $files = glob(base_path('config/*.php')) ?: [];
        sort($files);
        $map = [];
        foreach ($files as $absPath) {
            $map['config/'.basename($absPath)] = $absPath;
        }

        return $map;
    }

    /**
     * Tokenizes a PHP file and returns raw env() calls, App\Support\Env::* calls,
     * and any function/fn closure declarations.
     *
     * @return array{
     *     raw_env: array<int, array{0: int, 1: string}>,
     *     env_helper: array<int, array{0: string, 1: string, 2: int}>,
     *     closures: array<int, int>
     * }
     */
    private function scanPhpFile(string $absPath): array
    {
        $tokens = token_get_all((string) file_get_contents($absPath));
        $sig = [];
        foreach ($tokens as $tok) {
            if (is_array($tok) && in_array($tok[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)) {
                continue;
            }
            $sig[] = $tok;
        }

        $rawEnv = [];
        $envHelper = [];
        $closures = [];
        $count = count($sig);

        for ($i = 0; $i < $count; $i++) {
            $tok = $sig[$i];

            if (is_array($tok) && in_array($tok[0], [T_FUNCTION, T_FN], true)) {
                $closures[] = $tok[2];
            }

            if (is_array($tok) && $tok[0] === T_STRING && strtolower($tok[1]) === 'env') {
                // Check raw env() / \env() call.
                if (($sig[$i + 1] ?? null) === '(') {
                    $prev = $sig[$i - 1] ?? null;
                    if (is_array($prev) && $prev[0] === T_NS_SEPARATOR) {
                        $prev = $sig[$i - 2] ?? null;
                    }
                    $skipPrev = is_array($prev) && in_array($prev[0], [
                        T_OBJECT_OPERATOR,
                        T_NULLSAFE_OBJECT_OPERATOR,
                        T_DOUBLE_COLON,
                        T_FUNCTION,
                        T_NEW,
                        T_CONST,
                        T_CLASS,
                    ], true);

                    if (! $skipPrev) {
                        $arg = $sig[$i + 2] ?? null;
                        $key = is_array($arg) && $arg[0] === T_CONSTANT_ENCAPSED_STRING
                            ? stripcslashes(substr($arg[1], 1, -1))
                            : '<DYNAMIC>';
                        $rawEnv[] = [$tok[2], $key];
                    }
                }

                // Check App\Support\Env::method(key, ...) call.
                $op = $sig[$i + 1] ?? null;
                $method = $sig[$i + 2] ?? null;
                $lp = $sig[$i + 3] ?? null;
                if (
                    $tok[1] === 'Env'
                    && is_array($op) && $op[0] === T_DOUBLE_COLON
                    && is_array($method) && $method[0] === T_STRING
                    && $lp === '('
                ) {
                    $arg = $sig[$i + 4] ?? null;
                    $key = is_array($arg) && $arg[0] === T_CONSTANT_ENCAPSED_STRING
                        ? stripcslashes(substr($arg[1], 1, -1))
                        : '<DYNAMIC>';
                    $envHelper[] = [$method[1], $key, $tok[2]];
                }
            }
        }

        return [
            'raw_env' => $rawEnv,
            'env_helper' => $envHelper,
            'closures' => $closures,
        ];
    }

    /**
     * @return array<int, array{file: string, method: string, key: string, args: array<int, mixed>}>
     */
    private function discoverEnvHelperCalls(): array
    {
        $entries = [];
        foreach ($this->configFiles() as $relativePath => $absPath) {
            $tokens = token_get_all((string) file_get_contents($absPath));
            $sig = [];
            foreach ($tokens as $tok) {
                if (is_array($tok) && in_array($tok[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)) {
                    continue;
                }
                $sig[] = $tok;
            }

            $count = count($sig);
            for ($i = 0; $i < $count; $i++) {
                $tok = $sig[$i];
                if (! is_array($tok) || $tok[0] !== T_STRING || $tok[1] !== 'Env') {
                    continue;
                }
                $op = $sig[$i + 1] ?? null;
                $method = $sig[$i + 2] ?? null;
                $lp = $sig[$i + 3] ?? null;
                if (! is_array($op) || $op[0] !== T_DOUBLE_COLON || ! is_array($method) || $method[0] !== T_STRING || $lp !== '(') {
                    continue;
                }

                $arg = $sig[$i + 4] ?? null;
                $key = is_array($arg) && $arg[0] === T_CONSTANT_ENCAPSED_STRING
                    ? stripcslashes(substr($arg[1], 1, -1))
                    : '<DYNAMIC>';

                $extraArgs = $this->extractExtraLiteralArgs($sig, $i + 5, $method[1]);
                $entries[] = [
                    'file' => $relativePath,
                    'method' => $method[1],
                    'key' => $key,
                    'args' => $extraArgs,
                ];
            }
        }

        return $entries;
    }

    /**
     * Extracts literal numeric min/max bounds for Env::nullableFloat when present.
     *
     * @param  array<int, mixed>  $sig
     * @return array<int, mixed>
     */
    private function extractExtraLiteralArgs(array $sig, int $start, string $method): array
    {
        if ($method !== 'nullableFloat') {
            return [];
        }

        $depth = 1;
        $parts = [];
        $current = [];
        $n = count($sig);
        for ($j = $start; $j < $n && $depth > 0; $j++) {
            $t = $sig[$j];
            if ($t === '(') {
                $depth++;
                $current[] = $t;
            } elseif ($t === ')') {
                $depth--;
                if ($depth === 0) {
                    if ($current !== []) {
                        $parts[] = $current;
                    }
                    break;
                }
                $current[] = $t;
            } elseif ($t === ',' && $depth === 1) {
                if ($current !== []) {
                    $parts[] = $current;
                }
                $current = [];
            } else {
                $current[] = $t;
            }
        }

        $bounds = [];
        foreach ($parts as $part) {
            if (count($part) === 1 && is_array($part[0]) && in_array($part[0][0], [T_DNUMBER, T_LNUMBER], true)) {
                $bounds[] = (float) $part[0][1];
            } elseif (count($part) === 2 && $part[0] === '-' && is_array($part[1]) && in_array($part[1][0], [T_DNUMBER, T_LNUMBER], true)) {
                $bounds[] = -(float) $part[1][1];
            }
        }

        return count($bounds) === 2 ? $bounds : [];
    }

    /** @param array<int, mixed> $args */
    private function invokeEnvHelper(string $method, string $key, array $args): mixed
    {
        return match ($method) {
            'raw' => Env::raw($key),
            'string' => Env::string($key),
            'stringOrDefault' => Env::stringOrDefault($key, '__DEFAULT__'),
            'positiveInt' => Env::positiveInt($key, 12345),
            'nullablePositiveInt' => Env::nullablePositiveInt($key),
            'nullableInt' => Env::nullableInt($key),
            'nullableBool' => Env::nullableBool($key),
            'nullableFloat' => count($args) === 2
                ? Env::nullableFloat($key, (float) $args[0], (float) $args[1])
                : Env::nullableFloat($key),
            default => $this->fail("Unsupported App\\Support\\Env method discovered: {$method}"),
        };
    }

    private function assertMalformedWithoutLeak(string $key, callable $callback): void
    {
        try {
            $callback();
            $this->fail("Expected MalformedEnv to be thrown for key [{$key}].");
        } catch (MalformedEnv $e) {
            $this->assertStringContainsString($key, $e->getMessage());
            $this->assertStringNotContainsString(self::SENTINEL_SECRET, $e->getMessage());
        }
    }

    private function assertUnavailable503(callable $callback, string $expectedEnvKey): void
    {
        try {
            $callback();
            $this->fail("Expected HttpException(503) for [{$expectedEnvKey}].");
        } catch (HttpException $e) {
            $this->assertSame(503, $e->getStatusCode());
        }

        Log::shouldHaveReceived('critical')
            ->withArgs(fn (string $msg, array $ctx): bool => ($ctx['configuration'] ?? null) === $expectedEnvKey)
            ->once();
    }

    /**
     * @param  array<string, mixed>  $values
     */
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

    private function restoreEnvRepository(?RepositoryInterface $repository): void
    {
        $prop = new ReflectionProperty(LaravelEnv::class, 'repository');
        $prop->setValue(null, $repository);
    }
}
