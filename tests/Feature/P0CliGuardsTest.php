<?php

namespace Tests\Feature;

use App\Models\JobNews;
use App\Models\MobileNotification;
use App\Models\User;
use App\Models\UserFcmToken;
use App\Models\VaultFile;
use App\Models\VaultFolder;
use App\Services\JobsImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Invariant tests for Backend P0 CLI guard fixes: B7, B44 (and C40 vault warning ordering/metadata).
 */
class P0CliGuardsTest extends TestCase
{
    use RefreshDatabase;

    // ------------------------------------------------------------------ B7

    public static function invalidDaysCases(): iterable
    {
        return [
            'zero_int' => [0],
            'zero_str' => ['0'],
            'negative_one' => [-1],
            'negative_thirty' => [-30],
            'negative_str' => ['-30'],
            'leading_zero' => ['01'],
            'alpha' => ['abc'],
            'float_str' => ['1.5'],
            'empty' => [''],
            'whitespace' => ['   '],
            'leading_space' => [' 10'],
            'trailing_space' => ['10 '],
            'trailing_newline' => ["10\n"],
            'plus_sign' => ['+10'],
            'scientific' => ['1e2'],
            'overflow' => ['9999999999999999999999999'],
            'bool_true' => [true],
            'bool_false' => [false],
        ];
    }

    #[DataProvider('invalidDaysCases')]
    public function test_b7_clean_stale_tokens_rejects_invalid_days_and_deactivates_zero_tokens(mixed $invalidDays): void
    {
        $user = User::factory()->create();
        UserFcmToken::create([
            'user_id' => $user->id,
            'token' => 'fresh-token-1',
            'is_active' => true,
            'last_seen_at' => now(),
        ]);
        UserFcmToken::create([
            'user_id' => $user->id,
            'token' => 'very-old-token-1',
            'is_active' => true,
            'last_seen_at' => now()->subDays(500),
        ]);

        $exitCode = Artisan::call('fcm:clean-tokens', ['--days' => $invalidDays]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Invalid --days value', Artisan::output());
        $this->assertSame(2, UserFcmToken::where('is_active', true)->count());
    }

    public function test_b7_clean_stale_tokens_accepts_positive_integer_days(): void
    {
        $user = User::factory()->create();
        $fresh = UserFcmToken::create([
            'user_id' => $user->id,
            'token' => 'fresh-token-ok',
            'is_active' => true,
            'last_seen_at' => now()->subDays(10),
        ]);
        $stale = UserFcmToken::create([
            'user_id' => $user->id,
            'token' => 'stale-token-ok',
            'is_active' => true,
            'last_seen_at' => now()->subDays(45),
        ]);

        $this->artisan('fcm:clean-tokens', ['--days' => '30'])
            ->expectsOutputToContain('Deactivated 1 stale FCM tokens (not seen in >30 days).')
            ->assertExitCode(0);

        $this->assertTrue($fresh->fresh()->is_active);
        $this->assertFalse($stale->fresh()->is_active);
    }

    // ------------------------------------------------------------------ B44a

    public function test_b44a_cleanup_legacy_jobs_preserves_active_sources_and_deletes_legacy_sources(): void
    {
        $activeSources = [
            'direct',
            JobsImportService::SOURCE_MANUAL,
            JobsImportService::SOURCE_UPLOAD,
            JobsImportService::SOURCE_SHEET,
            'Saudi Aggregator',
        ];

        $kept = [];
        foreach ($activeSources as $idx => $source) {
            $kept[$source] = JobNews::create([
                'language' => 'en',
                'title' => "Active Job {$idx}",
                'body' => "## Details\n- Active role",
                'source' => $source,
                'apply_url' => "https://careers.example.sa/jobs/{$idx}",
                'published_at' => now()->subDay(),
                'is_published' => true,
            ]);
        }

        $legacySources = ['rss', 'legacy_scraper', 'manual_old', '', '   '];
        $removed = [];
        foreach ($legacySources as $idx => $source) {
            $removed[] = JobNews::create([
                'language' => 'en',
                'title' => "Legacy Job {$idx}",
                'body' => "## Details\n- Legacy role",
                'source' => $source,
                'apply_url' => "https://careers.example.sa/legacy/{$idx}",
                'published_at' => now()->subDay(),
                'is_published' => true,
            ]);
        }

        $expiredActive = JobNews::create([
            'language' => 'en',
            'title' => 'Expired Sheet Job',
            'body' => "## Details\n- Old role",
            'source' => JobsImportService::SOURCE_SHEET,
            'apply_url' => 'https://careers.example.sa/expired',
            'published_at' => now()->subDays(45),
            'is_published' => true,
        ]);

        $this->artisan('jobs:cleanup-legacy', ['--days' => 30])
            ->assertExitCode(0);

        foreach ($kept as $source => $row) {
            $this->assertDatabaseHas('job_news', ['id' => $row->id]);
        }
        foreach ($removed as $row) {
            $this->assertDatabaseMissing('job_news', ['id' => $row->id]);
        }
        $this->assertDatabaseMissing('job_news', ['id' => $expiredActive->id]);
    }

    // ------------------------------------------------------------------ B44b

    public function test_b44b_repair_job_listings_skips_reclassification_for_ai_enriched_telegram_jobs(): void
    {
        $enriched = JobNews::create([
            'language' => 'en',
            'title' => 'Senior Cloud Architect',
            'company' => 'CloudCo',
            'location' => 'جدة',
            'city' => 'jeddah',
            'is_remote' => true,
            'category' => 'tech',
            'body' => "مطلوب مهندس سحابي في الرياض\nدورة تدريبية عبر Zoom\nللتقديم عبر الرابط",
            'apply_url' => 'https://careers.cloudco.sa/jobs/1',
            'external_source' => 'telegram_jobs4ksa',
            'external_id' => 'enriched-1',
            'is_published' => true,
            'valid_from' => today(),
            'valid_until' => today()->addDays(15),
            'ai_enriched_at' => now(),
        ]);

        $unenriched = JobNews::create([
            'language' => 'ar',
            'title' => '🔴) عاجل | مطلوب محاسب بالقطيف',
            'company' => 'FinanceCo',
            'location' => 'الرياض',
            'city' => 'riyadh',
            'is_remote' => true,
            'body' => "🔴) عاجل | مطلوب محاسب بالقطيف\nالخبرة سنتين\nللتقديم: cv@financeco.sa",
            'apply_email' => 'cv@financeco.sa',
            'external_source' => 'telegram_jobmag',
            'external_id' => 'unenriched-1',
            'is_published' => true,
            'valid_from' => today(),
            'valid_until' => today()->addDays(15),
            'ai_enriched_at' => null,
        ]);

        $this->artisan('jobs:repair-listings')->assertExitCode(0);

        $enriched->refresh();
        $this->assertTrue($enriched->is_published);
        $this->assertSame('en', $enriched->language);
        $this->assertSame('Senior Cloud Architect', $enriched->title);
        $this->assertSame('jeddah', $enriched->city);
        $this->assertSame('جدة', $enriched->location);
        $this->assertTrue($enriched->is_remote);
        $this->assertSame('tech', $enriched->category);

        $unenriched->refresh();
        $this->assertSame('مطلوب محاسب بالقطيف', $unenriched->title);
        $this->assertSame('qatif', $unenriched->city);
        $this->assertFalse($unenriched->is_remote);
    }

    // --------------------------------------------------------- B44c + C40

    public static function alreadyExpiredFreezeCases(): iterable
    {
        return [
            'expired_400d_ago' => [400],
            'expired_365d_ago' => [365],
            'expired_360d_ago' => [360],
        ];
    }

    #[DataProvider('alreadyExpiredFreezeCases')]
    public function test_b44c_prune_grants_at_least_30_day_warning_window_when_freezing_overdue_unfrozen_user(
        int $expiredDaysAgo,
    ): void {
        Carbon::setTestNow(Carbon::parse('2026-12-19 12:00:00', 'UTC'));
        Storage::fake('vault_local');
        config([
            'monetization.vault.disk' => 'vault_local',
            'monetization.vault.retention_days' => 365,
            'monetization.vault.billing_grace_days' => 3,
        ]);

        try {
            $user = User::factory()->create([
                'is_premium' => false,
                'premium_until' => Carbon::now('UTC')->subDays($expiredDaysAgo),
                'vault_frozen_since' => null,
                'vault_delete_after' => null,
                'vault_warned_30d_at' => null,
                'vault_warned_7d_at' => null,
            ]);
            $path = $this->seedVaultFile($user);

            // Day 0: freezes with >= 30d window, sends 30d warning, purges 0 files.
            $this->artisan('vault:prune-expired')->assertExitCode(0);

            $user->refresh();
            $this->assertNotNull($user->vault_frozen_since);
            $this->assertTrue(
                $user->vault_delete_after->greaterThanOrEqualTo(Carbon::now('UTC')->addDays(30)),
                'Overdue unfrozen user must receive at least a 30-day warning window before deletion.',
            );
            $this->assertSame(1, VaultFile::where('user_id', $user->id)->count());
            Storage::disk('vault_local')->assertExists($path);

            $warnings = MobileNotification::where('user_id', $user->id)
                ->where('type', 'vault_retention_warning')
                ->get();
            $this->assertCount(1, $warnings);
            $this->assertSame(30, $warnings[0]->text_params['days_remaining'] ?? null);
            $this->assertNotEmpty($warnings[0]->text_params['delete_after'] ?? null);

            // Day 1: still 0 purged and no duplicate warning.
            Carbon::setTestNow(Carbon::now('UTC')->addDay());
            $this->artisan('vault:prune-expired')->assertExitCode(0);
            $this->assertSame(1, VaultFile::where('user_id', $user->id)->count());
            $this->assertSame(1, MobileNotification::where('user_id', $user->id)->where('type', 'vault_retention_warning')->count());

            // Day 23: sends final 7-day warning, still 0 purged.
            Carbon::setTestNow(Carbon::now('UTC')->addDays(22));
            $this->artisan('vault:prune-expired')->assertExitCode(0);
            $this->assertSame(1, VaultFile::where('user_id', $user->id)->count());
            $warnings = MobileNotification::where('user_id', $user->id)
                ->where('type', 'vault_retention_warning')
                ->orderBy('id')
                ->get();
            $this->assertCount(2, $warnings);
            $this->assertSame(7, $warnings[1]->text_params['days_remaining'] ?? null);

            // Day 30+: purges files after full warning window elapses.
            Carbon::setTestNow(Carbon::now('UTC')->addDays(8));
            $this->artisan('vault:prune-expired')->assertExitCode(0);
            $this->assertSame(0, VaultFile::where('user_id', $user->id)->count());
            Storage::disk('vault_local')->assertMissing($path);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_c40_prefrozen_user_within_7_days_does_not_reverse_warning_order_on_day_1(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-19 12:00:00', 'UTC'));
        Storage::fake('vault_local');
        config([
            'monetization.vault.disk' => 'vault_local',
            'monetization.vault.retention_days' => 365,
            'monetization.vault.billing_grace_days' => 3,
        ]);

        try {
            $user = User::factory()->create([
                'is_premium' => false,
                'premium_until' => Carbon::now('UTC')->subDays(361),
                'vault_frozen_since' => Carbon::now('UTC')->subDays(361),
                'vault_delete_after' => Carbon::now('UTC')->addDays(4),
                'vault_warned_30d_at' => null,
                'vault_warned_7d_at' => null,
            ]);
            $this->seedVaultFile($user);

            // Day 0: sends only the 7-day warning and marks both warned timestamps.
            $this->artisan('vault:prune-expired')->assertExitCode(0);
            $user->refresh();
            $this->assertNotNull($user->vault_warned_7d_at);
            $this->assertNotNull($user->vault_warned_30d_at);

            $warnings = MobileNotification::where('user_id', $user->id)
                ->where('type', 'vault_retention_warning')
                ->get();
            $this->assertCount(1, $warnings);
            $this->assertSame(7, $warnings[0]->text_params['days_remaining'] ?? null);

            // Day 1: must NOT send a 30-day warning after the 7-day warning.
            Carbon::setTestNow(Carbon::now('UTC')->addDay());
            $this->artisan('vault:prune-expired')->assertExitCode(0);
            $this->assertSame(1, MobileNotification::where('user_id', $user->id)->where('type', 'vault_retention_warning')->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    private function seedVaultFile(User $user): string
    {
        $folder = VaultFolder::create([
            'user_id' => $user->id,
            'name' => 'Docs',
            'slug' => 'docs-'.$user->id,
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

        return $path;
    }
}
