<?php

namespace Tests\Feature;

use App\Jobs\RecordJobShareClick;
use App\Models\JobNews;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class PerfClicksAndIndexesTest extends TestCase
{
    use RefreshDatabase;

    private function createJob(array $overrides = []): JobNews
    {
        static $seq = 1;
        $seq++;

        return JobNews::create(array_merge([
            'language' => 'en',
            'title' => "Platform Engineer {$seq}",
            'company' => 'Sirati Corp',
            'location' => 'Riyadh, Saudi Arabia',
            'city' => 'riyadh',
            'is_remote' => false,
            'body' => 'Build fast backend services.',
            'category' => 'software',
            'apply_url' => "https://jobs.lever.co/sirati/platform-{$seq}",
            'apply_email' => null,
            'published_at' => now()->subDay(),
            'valid_from' => today()->subDay(),
            'valid_until' => today()->addDays(14),
            'is_published' => true,
            'external_source' => 'lever_sirati',
            'external_id' => "lv-{$seq}",
            'is_verified' => true,
            'source_type' => 'ats',
            'employment_type' => 'full_time',
            'skills_required' => ['Laravel', 'MySQL'],
        ], $overrides));
    }

    /** @return list<string>|null */
    private function indexColumns(string $table, string $indexName): ?array
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (($index['name'] ?? null) === $indexName) {
                return $index['columns'] ?? [];
            }
        }

        return null;
    }

    public function test_performance_indexes_migration_up_down_and_idempotency_on_sqlite(): void
    {
        $migrationPath = database_path('migrations/2026_12_21_000001_add_api_performance_indexes.php');
        $migration = require $migrationPath;

        // After RefreshDatabase (which runs all migrations), indexes exist with exact column order.
        $this->assertSame(['user_id', 'updated_at', 'id'], $this->indexColumns('generated_cvs', 'generated_cvs_user_updated_id_idx'));
        $this->assertSame(['is_published', 'published_at', 'id'], $this->indexColumns('job_news', 'job_news_pub_published_id_idx'));
        $this->assertSame(['user_id', 'read_at', 'created_at'], $this->indexColumns('mobile_notifications', 'mobile_notifications_user_read_created_idx'));

        // MySQL-only functional index is cleanly skipped on SQLite.
        $this->assertFalse(Schema::hasIndex('users', 'users_email_lower_idx'));

        // Pre-existing vault/job_news/cv indexes remain present.
        $this->assertTrue(Schema::hasIndex('vault_files', 'vault_files_user_folder_created_idx'));
        $this->assertTrue(Schema::hasIndex('vault_folders', 'vault_folders_user_sort_idx'));
        $this->assertTrue(Schema::hasIndex('job_news', 'job_news_lang_pub_until_idx'));
        $this->assertTrue(Schema::hasIndex('generated_cvs', 'generated_cvs_user_idempotency_unique'));

        // up() is idempotent.
        $migration->up();
        $this->assertTrue(Schema::hasIndex('generated_cvs', 'generated_cvs_user_updated_id_idx'));
        $this->assertTrue(Schema::hasIndex('job_news', 'job_news_pub_published_id_idx'));
        $this->assertTrue(Schema::hasIndex('mobile_notifications', 'mobile_notifications_user_read_created_idx'));

        // down() drops only indexes created by this migration.
        $migration->down();
        $this->assertFalse(Schema::hasIndex('generated_cvs', 'generated_cvs_user_updated_id_idx'));
        $this->assertFalse(Schema::hasIndex('job_news', 'job_news_pub_published_id_idx'));
        $this->assertFalse(Schema::hasIndex('mobile_notifications', 'mobile_notifications_user_read_created_idx'));

        // Pre-existing indexes must NOT be dropped by down().
        $this->assertTrue(Schema::hasIndex('vault_files', 'vault_files_user_folder_created_idx'));
        $this->assertTrue(Schema::hasIndex('vault_folders', 'vault_folders_user_sort_idx'));
        $this->assertTrue(Schema::hasIndex('job_news', 'job_news_lang_pub_until_idx'));
        $this->assertTrue(Schema::hasIndex('generated_cvs', 'generated_cvs_user_idempotency_unique'));

        // down() is idempotent.
        $migration->down();

        // Re-running up() restores all three indexes cleanly.
        $migration->up();
        $this->assertSame(['user_id', 'updated_at', 'id'], $this->indexColumns('generated_cvs', 'generated_cvs_user_updated_id_idx'));
        $this->assertSame(['is_published', 'published_at', 'id'], $this->indexColumns('job_news', 'job_news_pub_published_id_idx'));
        $this->assertSame(['user_id', 'read_at', 'created_at'], $this->indexColumns('mobile_notifications', 'mobile_notifications_user_read_created_idx'));
    }

    public function test_public_jobs_dispatches_click_job_with_exact_attributes_across_all_actions(): void
    {
        $this->travelTo(now()->startOfSecond());
        $expectedCreatedAt = now()->toDateTimeString();

        $urlJob = $this->createJob([
            'apply_url' => 'https://jobs.lever.co/sirati/backend-lead',
            'apply_email' => null,
        ]);
        $emailJob = $this->createJob([
            'apply_url' => null,
            'apply_email' => 'careers@sirati.example',
        ]);

        Queue::fake();

        // 1. Job detail view (web)
        $this->get($urlJob->publicPath().'?ref=share_1&utm_source=whatsapp.web')
            ->assertOk();

        // 2. Apply via URL (android)
        $this->withHeaders([
            'User-Agent' => 'Mozilla/5.0 (Linux; Android 14; Pixel 8)',
        ])->get("/go/jobs/{$urlJob->id}/apply?ref=refA&utm_source=social")
            ->assertRedirect("https://jobs.lever.co/sirati/backend-lead?utm_source=siratie&utm_medium=job_share&utm_campaign=job_{$urlJob->id}");

        // 3. Apply via email (ios)
        $this->withHeaders([
            'User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X)',
        ])->get("/go/jobs/{$emailJob->id}/apply?ref=refB&utm_source=mail")
            ->assertRedirect('mailto:careers@sirati.example?subject='.rawurlencode($emailJob->title));

        // 4. Tailor CV (ios)
        $this->withHeaders([
            'User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X)',
        ])->get("/go/jobs/{$urlJob->id}/tailor?ref=refC")
            ->assertStatus(302);

        // 5. Open app (android)
        $this->withHeaders([
            'User-Agent' => 'Mozilla/5.0 (Linux; Android 14; Pixel 8)',
        ])->get("/go/jobs/{$urlJob->id}/app?ref=refD&utm_source=banner")
            ->assertStatus(302);

        // Nothing written synchronously while queued.
        $this->assertSame(0, DB::table('job_share_clicks')->count());

        $expected = [
            [$urlJob->id, 'view', 'share_1', 'whatsapp.web', 'web'],
            [$urlJob->id, 'apply', 'refA', 'social', 'android'],
            [$emailJob->id, 'apply', 'refB', 'mail', 'ios'],
            [$urlJob->id, 'tailor_cv', 'refC', null, 'ios'],
            [$urlJob->id, 'open_app', 'refD', 'banner', 'android'],
        ];

        Queue::assertPushed(RecordJobShareClick::class, count($expected));

        foreach ($expected as [$jobId, $event, $ref, $utm, $platform]) {
            Queue::assertPushed(
                RecordJobShareClick::class,
                fn (RecordJobShareClick $job): bool => $job->jobNewsId === $jobId
                    && $job->event === $event
                    && $job->refCode === $ref
                    && $job->utmSource === $utm
                    && $job->platform === $platform
                    && $job->createdAt === $expectedCreatedAt
            );
        }
    }

    public function test_record_job_share_click_persists_exact_row_including_original_timestamp(): void
    {
        $job = $this->createJob();
        $dispatchTime = now()->subMinutes(10)->startOfSecond()->toDateTimeString();

        $clickJob = new RecordJobShareClick(
            jobNewsId: $job->id,
            event: 'apply',
            refCode: 'worker_ref',
            utmSource: 'telegram_ch',
            platform: 'android',
            createdAt: $dispatchTime,
        );

        $clickJob->handle();

        $this->assertDatabaseHas('job_share_clicks', [
            'job_news_id' => $job->id,
            'event' => 'apply',
            'ref_code' => 'worker_ref',
            'utm_source' => 'telegram_ch',
            'platform' => 'android',
            'created_at' => $dispatchTime,
        ]);
    }

    public function test_sync_queue_persists_click_row_transparently(): void
    {
        $job = $this->createJob();

        $this->get($job->publicPath().'?ref=sync_ok&utm_source=direct')
            ->assertOk();

        $this->assertDatabaseHas('job_share_clicks', [
            'job_news_id' => $job->id,
            'event' => 'view',
            'ref_code' => 'sync_ok',
            'utm_source' => 'direct',
            'platform' => 'web',
        ]);
    }

    public function test_dispatch_failure_does_not_interrupt_job_page_or_redirect(): void
    {
        $job = $this->createJob([
            'apply_url' => 'https://jobs.lever.co/sirati/resilient',
        ]);

        $failingDispatcher = \Mockery::mock(Dispatcher::class);
        $failingDispatcher->shouldReceive('dispatch')
            ->andThrow(new RuntimeException('Redis unavailable'));
        $this->app->instance(Dispatcher::class, $failingDispatcher);

        $this->get($job->publicPath().'?ref=err')
            ->assertOk();

        $this->get("/go/jobs/{$job->id}/apply?ref=err")
            ->assertRedirect("https://jobs.lever.co/sirati/resilient?utm_source=siratie&utm_medium=job_share&utm_campaign=job_{$job->id}");
    }

    public function test_job_handle_swallows_db_failure_and_logs_warning(): void
    {
        Log::spy();
        Schema::drop('job_share_clicks');

        $clickJob = new RecordJobShareClick(
            jobNewsId: 99,
            event: 'view',
            refCode: 'r1',
            utmSource: 'u1',
            platform: 'web',
            createdAt: now()->toDateTimeString(),
        );

        $clickJob->handle();

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'JobShareClick')
                && ($context['job_news_id'] ?? null) === 99
                && ($context['event'] ?? null) === 'view');
    }
}
