<?php

namespace Tests\Feature;

use App\Cv\CvExportGuard;
use App\Enums\AiStatus;
use App\Exceptions\SubscriptionRequiredException;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Services\Subscriptions\SubscriptionGate;
use Database\Seeders\CvTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CvEditQuotaAndCancelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CvTemplateSeeder::class);
    }

    public function test_daily_cv_edit_limit_handles_null_negative_and_configured_values(): void
    {
        $gate = app(SubscriptionGate::class);

        config(['monetization.free.daily_cv_edit_regenerations' => null]);
        $this->assertNull($gate->dailyCvEditLimit());

        foreach ([0 => 0, 1 => 1, 2 => 2, 7 => 7] as $configured => $expected) {
            config(['monetization.free.daily_cv_edit_regenerations' => $configured]);
            $this->assertSame($expected, $gate->dailyCvEditLimit());
        }

        config(['monetization.free.daily_cv_edit_regenerations' => -5]);
        try {
            $gate->dailyCvEditLimit();
            $this->fail('Expected 503 HttpException for negative daily_cv_edit_regenerations.');
        } catch (HttpException $exception) {
            $this->assertSame(503, $exception->getStatusCode());
        }
    }

    public function test_edit_regeneration_quota_is_separate_from_creation_quota(): void
    {
        $this->enforceMonetization();
        config([
            'monetization.free.daily_cv_generations' => 1,
            'monetization.free.daily_cv_edit_regenerations' => 2,
        ]);

        $gate = app(SubscriptionGate::class);
        $user = User::factory()->create();
        $cv = $this->createCv($user);

        // Creation quota is now exhausted (1/1), yet edit regeneration quota is untouched (0/2).
        $this->assertSame(1, $gate->cvGenerationsUsedToday($user));
        $this->assertSame(0, $gate->cvEditRegenerationsUsedToday($user));

        $gate->assertCanRegenerateCv($user);
        $gate->recordEditRegeneration($user, $cv);
        $this->assertSame(1, $gate->cvEditRegenerationsUsedToday($user));

        $gate->assertCanRegenerateCv($user);
        $gate->recordEditRegeneration($user, $cv);
        $this->assertSame(2, $gate->cvEditRegenerationsUsedToday($user));

        // Edit quota is now exhausted (2/2): assertCanRegenerateCv throws 402 with daily_cv_edit_quota.
        try {
            $gate->assertCanRegenerateCv($user);
            $this->fail('Expected SubscriptionRequiredException when edit quota is exhausted.');
        } catch (SubscriptionRequiredException $exception) {
            $this->assertSame(402, $exception->getStatusCode());
            $request = \Illuminate\Http\Request::create('/api/generated-cvs/'.$cv->id, 'PUT');
            $request->headers->set('Accept', 'application/json');
            $payload = $exception->render($request)->getData(true);
            $this->assertSame('daily_cv_edit_quota', $payload['feature']);
            $this->assertSame(2, $payload['paywall']['limit']);
            $this->assertSame(2, $payload['paywall']['used']);
            $this->assertNotEmpty($payload['paywall']['resets_at']);
        }

        // Refunding creation quota frees creation slot without affecting edit quota, and vice versa.
        $this->assertTrue($gate->refundQuotaForCv($cv, isEditRegeneration: false));
        $this->assertSame(0, $gate->cvGenerationsUsedToday($user));
        $this->assertSame(2, $gate->cvEditRegenerationsUsedToday($user));
        $gate->assertCanGenerateCv($user);
    }

    public function test_subscribers_and_unenforced_mode_bypass_edit_regeneration_quota(): void
    {
        $this->expectNotToPerformAssertions();

        $gate = app(SubscriptionGate::class);
        config(['monetization.free.daily_cv_edit_regenerations' => 0]);

        $freeUser = User::factory()->create();
        config(['monetization.enabled' => false]);
        $gate->assertCanRegenerateCv($freeUser);

        $this->enforceMonetization();
        $subscriber = User::factory()->create();
        $subscriber->grantSubscription(Carbon::now()->addMonth(), 'monthly');
        $gate->assertCanRegenerateCv($subscriber);

        config(['monetization.free.daily_cv_edit_regenerations' => null]);
        $gate->assertCanRegenerateCv($freeUser);
    }

    public function test_edit_regeneration_gate_fails_closed_when_monetization_config_missing_in_production(): void
    {
        $user = User::factory()->create();
        $gate = app(SubscriptionGate::class);
        $this->app['env'] = 'production';
        config(['monetization.enabled' => null]);

        try {
            $gate->assertCanRegenerateCv($user);
            $this->fail('Expected 503 HttpException when monetization.enabled is missing in production.');
        } catch (HttpException $exception) {
            $this->assertSame(503, $exception->getStatusCode());
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    public function test_refund_quota_for_cv_is_idempotent_and_scoped_to_today_and_latest_row(): void
    {
        $this->enforceMonetization();
        $gate = app(SubscriptionGate::class);
        $user = User::factory()->create();
        $otherUser = User::factory()->create();

        // Yesterday's creation & edit must never be refunded today.
        $this->travelTo(Carbon::now()->subDay()->startOfDay()->addHours(12));
        $yesterdayCv = $this->createCv($user);
        $gate->recordEditRegeneration($user, $yesterdayCv);
        $this->travelBack();

        $this->assertFalse($gate->refundQuotaForCv($yesterdayCv, isEditRegeneration: false));
        $this->assertFalse($gate->refundQuotaForCv($yesterdayCv, isEditRegeneration: true));

        // Today's CV creation: refunds once and never double-refunds on repeat calls.
        $todayCv = $this->createCv($user);
        $otherCv = $this->createCv($otherUser);

        $this->assertSame(1, $gate->cvGenerationsUsedToday($user));
        $this->assertTrue($gate->refundQuotaForCv($todayCv, isEditRegeneration: false));
        $this->assertFalse($gate->refundQuotaForCv($todayCv, isEditRegeneration: false));
        $this->assertSame(0, $gate->cvGenerationsUsedToday($user));
        $this->assertSame(1, $gate->cvGenerationsUsedToday($otherUser));

        // Two edit regenerations on the same CV today: refunding once refunds ONLY the latest one.
        $gate->recordEditRegeneration($user, $todayCv);
        $gate->recordEditRegeneration($user, $todayCv);
        $this->assertSame(2, $gate->cvEditRegenerationsUsedToday($user));

        $this->assertTrue($gate->refundQuotaForCv($todayCv, isEditRegeneration: true));
        $this->assertSame(1, $gate->cvEditRegenerationsUsedToday($user));

        // Refunding an unowned/null-user CV fails safely without throwing.
        $orphan = new GeneratedCv(['user_id' => null]);
        $this->assertFalse($gate->refundQuotaForCv($orphan, isEditRegeneration: false));
        $this->assertFalse($gate->refundQuotaForCv($otherCv, isEditRegeneration: true));
    }

    public function test_deleting_a_cv_preserves_creation_log_and_does_not_refund_quota(): void
    {
        $this->enforceMonetization();
        config(['monetization.free.daily_cv_generations' => 1]);

        $gate = app(SubscriptionGate::class);
        $user = User::factory()->create();
        $cv = $this->createCv($user);
        $cvId = $cv->id;

        $this->assertDatabaseHas('cv_creations', [
            'user_id' => $user->id,
            'generated_cv_id' => $cvId,
            'refunded_at' => null,
        ]);

        $cv->delete();

        $this->assertDatabaseHas('cv_creations', [
            'user_id' => $user->id,
            'generated_cv_id' => $cvId,
            'refunded_at' => null,
        ]);
        $this->assertSame(1, $gate->cvGenerationsUsedToday($user));
    }

    public function test_state_for_exposes_cv_and_cv_edit_quotas_accurately(): void
    {
        $this->enforceMonetization();
        config([
            'monetization.free.daily_cv_generations' => 1,
            'monetization.free.daily_cv_edit_regenerations' => 2,
        ]);

        $gate = app(SubscriptionGate::class);
        $freeUser = User::factory()->create();
        $cv = $this->createCv($freeUser);
        $gate->recordEditRegeneration($freeUser, $cv);
        $gate->recordEditRegeneration($freeUser, $cv);
        $gate->refundQuotaForCv($cv, isEditRegeneration: true);

        $freeState = $gate->stateFor($freeUser);
        $this->assertSame(['limit' => 1, 'used' => 1], $freeState['quota']['cv']);
        $this->assertSame(['limit' => 2, 'used' => 1], $freeState['quota']['cv_edit']);

        $subscriber = User::factory()->create();
        $subscriber->grantSubscription(Carbon::now()->addMonth(), 'monthly');
        $subState = $gate->stateFor($subscriber);
        $this->assertSame(['limit' => null, 'used' => 0], $subState['quota']['cv']);
        $this->assertSame(['limit' => null, 'used' => 0], $subState['quota']['cv_edit']);
    }

    public function test_export_guard_blocks_cancelled_cvs_without_completed_ai_output(): void
    {
        $this->enforceMonetization();
        $user = User::factory()->create();
        $user->grantSubscription(Carbon::now()->addMonth(), 'monthly');

        $cancelledNoAiOutput = $this->createCv($user, [
            'ai_status' => AiStatus::Cancelled,
            'ai_output' => null,
            'experience_input' => "Engineer | Acme | Riyadh | 01/2021 - Present\n- Built APIs.",
            'document' => null,
        ]);

        $this->assertSame(CvExportGuard::BLOCKED_CANCELLED, CvExportGuard::blockedReason($cancelledNoAiOutput));

        try {
            CvExportGuard::assertExportable($cancelledNoAiOutput, $user);
            $this->fail('Expected HttpException(422) for cancelled CV.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }

        $exportState = CvExportGuard::exportState($cancelledNoAiOutput);
        $this->assertFalse($exportState['ready']);
        $this->assertSame(CvExportGuard::BLOCKED_CANCELLED, $exportState['blocked_reason']);
        $this->assertNotEmpty($exportState['message_en']);
        $this->assertNotEmpty($exportState['message_ar']);

        // Unstructured experience + Cancelled (even with non-null ai_output) is also blocked as cancelled.
        $cancelledUnstructured = $this->createCv($user, [
            'ai_status' => AiStatus::Cancelled,
            'ai_output' => ['summary' => 'old'],
            'experience_input' => 'Worked in sales without structured headers.',
            'document' => null,
        ]);
        $this->assertSame(CvExportGuard::BLOCKED_CANCELLED, CvExportGuard::blockedReason($cancelledUnstructured));

        // Structured experience + non-null ai_output passes even if status were cancelled.
        $cancelledWithPriorAi = $this->createCv($user, [
            'ai_status' => AiStatus::Cancelled,
            'ai_output' => ['summary' => 'Completed earlier'],
            'experience_input' => "Engineer | Acme | Riyadh | 01/2021 - Present\n- Built APIs.",
            'document' => null,
        ]);
        $this->assertNull(CvExportGuard::blockedReason($cancelledWithPriorAi));
    }

    public function test_edit_quota_and_refund_migration_is_idempotent(): void
    {
        $migration = require database_path('migrations/2026_12_12_000003_add_edit_quota_and_cv_refunds.php');

        // Calling up() when columns and tables already exist must succeed cleanly.
        $migration->up();

        $this->assertTrue(Schema::hasColumn('cv_creations', 'generated_cv_id'));
        $this->assertTrue(Schema::hasColumn('cv_creations', 'refunded_at'));
        $this->assertTrue(Schema::hasTable('cv_edit_regenerations'));

        if (DB::getDriverName() === 'sqlite') {
            $migration->down();
            $this->assertFalse(Schema::hasColumn('cv_creations', 'generated_cv_id'));
            $this->assertFalse(Schema::hasColumn('cv_creations', 'refunded_at'));
            $this->assertFalse(Schema::hasTable('cv_edit_regenerations'));

            $migration->up();
            $migration->up();

            $this->assertTrue(Schema::hasColumn('cv_creations', 'generated_cv_id'));
            $this->assertTrue(Schema::hasColumn('cv_creations', 'refunded_at'));
            $this->assertTrue(Schema::hasTable('cv_edit_regenerations'));
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createCv(User $user, array $overrides = []): GeneratedCv
    {
        return GeneratedCv::create(array_merge([
            'user_id' => $user->id,
            'full_name' => 'Sara Ahmed',
            'email' => 'sara@example.com',
            'phone' => '+966500000000',
            'linkedin' => null,
            'location' => 'Riyadh',
            'target_job_title' => 'Engineer',
            'language' => 'en',
            'summary_input' => 'Backend developer',
            'skills_input' => 'Laravel, PHP',
            'experience_input' => "Engineer | Acme | Riyadh | 01/2020 - 12/2022\n- Built and shipped internal REST APIs.",
            'education_input' => 'BSc Computer Science | KSU | 09/2015 - 06/2019',
            'generated_markdown' => "## Experience\nEngineer, Acme, 2020 - 2022\n- Built APIs.",
            'form_payload' => [],
            'ai_status' => AiStatus::Completed,
            'score_total' => 80,
            'grade' => 'B',
        ], $overrides));
    }
}
