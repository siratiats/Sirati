<?php

namespace Tests\Feature;

use App\Contracts\CvAiProvider;
use App\Cv\CvDocument;
use App\Cv\LocalizedText;
use App\Cv\PersonalDetails;
use App\Enums\AiStatus;
use App\Exceptions\AiRefusalException;
use App\Exceptions\AiTruncationException;
use App\Jobs\GenerateCvContentJob;
use App\Jobs\SendPushNotificationJob;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Services\AtsScoringService;
use App\Services\Subscriptions\SubscriptionGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class CvEditPreservationAndRetryTest extends TestCase
{
    use RefreshDatabase;

    public function test_original_user_inputs_are_preserved_across_create_ai_completion_and_update(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $provider = $this->configuredProvider();
        $provider->shouldReceive('generateCv')
            ->twice()
            ->andReturn([
                'cv_markdown' => "## Professional Summary\nAI polished summary.\n\n## Core Skills\nPHP, Laravel, SQL\n\n## Experience\n### Senior Engineer | Acme Corp\n2021 - Present\n- Delivered platform APIs.\n\n## Education\n### BSc Computer Science | King Saud University\n2020",
                'headline' => 'Principal Backend Engineer',
            ]);

        $richPayload = [
            'full_name' => 'Layla Al-Mansour',
            'email' => 'layla@example.com',
            'phone' => '+966501112233',
            'linkedin' => 'https://linkedin.com/in/layla-mansour',
            'location' => 'Riyadh',
            'target_job_title' => 'Senior Backend Engineer',
            'job_description_input' => 'Build resilient Laravel microservices.',
            'language' => 'en',
            'summary_input' => "Backend engineer with 6+ years building SaaS APIs.\nFocused on reliability and scale.",
            'skills_input' => "Backend | Laravel, PHP 8.3, PostgreSQL\nDevOps | Docker, Redis",
            'experience_input' => "Senior Backend Engineer | Acme Corp | Riyadh | 03/2021 - Present\n- Built high-throughput payment webhooks.\n- Cut p95 API latency by 40%.",
            'education_input' => "BSc Computer Science | King Saud University | Riyadh | 09/2016 - 06/2020",
            'certifications_input' => "AWS Solutions Architect | Amazon Web Services | 05/2023",
        ];

        $createResponse = $this->postJson('/api/generated-cvs', $richPayload);
        $createResponse->assertCreated();

        $cv = GeneratedCv::firstOrFail();

        // H1 invariant: *_input columns must retain exact user-authored headers, dates, and categories.
        foreach (['skills_input', 'experience_input', 'education_input', 'certifications_input', 'summary_input', 'target_job_title', 'location'] as $field) {
            $this->assertSame($richPayload[$field], $cv->getAttribute($field), "Field {$field} was overwritten on create.");
            $this->assertSame($richPayload[$field], $createResponse->json("data.{$field}"), "API response {$field} was overwritten on create.");
        }

        // Edit content and verify new *_input strings also remain intact after AI overlay.
        $editedPayload = [
            ...$richPayload,
            'skills_input' => "Backend | Laravel, Go, PostgreSQL\nCloud | AWS, Kubernetes",
            'experience_input' => "Staff Backend Engineer | Beta Tech | Jeddah | 01/2022 - Present\n- Architected multi-region event pipeline for 50k RPS.\n- Mentored 6 backend engineers.",
        ];

        $updateResponse = $this->putJson("/api/generated-cvs/{$cv->id}", $editedPayload);
        $updateResponse->assertOk();

        $cv->refresh();
        $this->assertSame($editedPayload['skills_input'], $cv->skills_input);
        $this->assertSame($editedPayload['experience_input'], $cv->experience_input);
        $this->assertSame($editedPayload['education_input'], $cv->education_input);
        $this->assertSame($editedPayload['certifications_input'], $cv->certifications_input);
    }

    public function test_noop_and_identity_only_edits_skip_ai_and_quota_while_preserving_other_language_and_sections(): void
    {
        $this->enforceMonetization();
        Queue::fake();

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $provider = $this->configuredProvider();
        $provider->shouldNotReceive('generateCv');
        $provider->shouldNotReceive('enhanceFromAnalysis');

        $bilingualDoc = new CvDocument(
            exportLanguage: 'en',
            personal: new PersonalDetails(
                fullName: LocalizedText::make(ar: 'ليلى المنصور', en: 'Layla Al-Mansour'),
                headline: LocalizedText::make(ar: 'مهندسة برمجيات', en: 'Backend Engineer'),
                email: 'layla@example.com',
                phone: '+966501112233',
                linkedin: null,
                location: LocalizedText::make(ar: 'الرياض', en: 'Riyadh'),
            ),
            summary: LocalizedText::make(ar: 'ملخص احترافي', en: 'AI crafted summary with measurable impact.'),
        );
        $initialDoc = $bilingualDoc->overlayGeneratedMarkdown(
            "## Professional Summary\nAI crafted summary with measurable impact.\n\n## Experience\n### Senior Engineer | Acme\n2021 - Present\n- Scaled API to 10M requests/day.",
            'en',
        );

        $payload = $this->basePayload([
            'linkedin' => null,
        ]);

        $cv = GeneratedCv::create([
            ...$payload,
            'user_id' => $user->id,
            'generated_markdown' => "## Professional Summary\nAI crafted summary with measurable impact.\n\n## Experience\n### Senior Engineer | Acme\n2021 - Present\n- Scaled API to 10M requests/day.",
            'form_payload' => $payload,
            'document' => $initialDoc->toArray(),
            'ai_status' => AiStatus::Completed,
            'ai_output' => ['cv_markdown' => 'ai-output'],
            'score_total' => 72,
            'grade' => 'B',
            'scorer_version' => AtsScoringService::SCORER_VERSION,
            'criteria' => [],
        ]);

        $gate = app(SubscriptionGate::class);

        // 1. No-op edit (identical payload) -> 200, 0 AI calls, 0 quota consumed, nothing mutated.
        $noopResponse = $this->withHeader('X-Sirati-Async', '1')
            ->putJson("/api/generated-cvs/{$cv->id}", $payload);

        $noopResponse->assertOk()
            ->assertJsonPath('data.ai_status', AiStatus::Completed->value)
            ->assertJsonPath('data.generated_markdown', $cv->generated_markdown);

        Queue::assertNotPushed(GenerateCvContentJob::class);
        $this->assertSame(0, $gate->cvEditRegenerationsUsedToday($user));

        // 2. Identity-only edit -> 200, 0 AI calls, 0 quota consumed, export stays ready,
        //    other language (ar) personal values & AI sections preserved, score updated.
        $identityPayload = [
            ...$payload,
            'full_name' => 'Layla K. Al-Mansour',
            'target_job_title' => 'Lead Backend Architect',
            'email' => 'layla.architect@example.com',
            'phone' => '+966559998877',
            'linkedin' => 'https://linkedin.com/in/layla-architect',
            'location' => 'Jeddah',
        ];

        $identityResponse = $this->withHeader('X-Sirati-Async', '1')
            ->putJson("/api/generated-cvs/{$cv->id}", $identityPayload);

        $identityResponse->assertOk()
            ->assertJsonPath('data.ai_status', AiStatus::Completed->value)
            ->assertJsonPath('data.export.ready', true)
            ->assertJsonPath('data.full_name', 'Layla K. Al-Mansour')
            ->assertJsonPath('data.linkedin', 'https://linkedin.com/in/layla-architect');

        Queue::assertNotPushed(GenerateCvContentJob::class);
        $this->assertSame(0, $gate->cvEditRegenerationsUsedToday($user));

        $cv->refresh();
        $updatedDoc = $cv->cvDocument();
        // English personal fields updated, Arabic counterparts preserved!
        $this->assertSame('Layla K. Al-Mansour', $updatedDoc->personal->fullName->en);
        $this->assertSame('ليلى المنصور', $updatedDoc->personal->fullName->ar);
        $this->assertSame('Lead Backend Architect', $updatedDoc->personal->headline->en);
        $this->assertSame('مهندسة برمجيات', $updatedDoc->personal->headline->ar);
        $this->assertSame('Jeddah', $updatedDoc->personal->location->en);
        $this->assertSame('الرياض', $updatedDoc->personal->location->ar);
        $this->assertSame('layla.architect@example.com', $updatedDoc->personal->email);
        $this->assertSame('+966559998877', $updatedDoc->personal->phone);
        $this->assertSame('https://linkedin.com/in/layla-architect', $updatedDoc->personal->linkedin);
        // AI-generated summary and experience untouched.
        $this->assertSame('AI crafted summary with measurable impact.', $updatedDoc->summary->en);
        $this->assertCount(1, $updatedDoc->experience ?? []);
        $this->assertSame('Scaled API to 10M requests/day.', $updatedDoc->experience[0]->bullets[0]->en);
        $this->assertSame('ai-output', $cv->ai_output['cv_markdown']);
    }

    public function test_content_edit_enforces_separate_edit_quota_and_preserves_prior_ai_on_async_and_sync_failure(): void
    {
        $this->enforceMonetization();
        config([
            'monetization.free.daily_cv_generations' => 1,
            'monetization.free.daily_cv_edit_regenerations' => 2,
        ]);
        Queue::fake([GenerateCvContentJob::class, SendPushNotificationJob::class]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $provider = $this->configuredProvider();
        $priorMarkdown = "## Professional Summary\nPrior golden AI summary.\n\n## Experience\n### Senior Engineer | Prior Co\n2020 - 2024\n- Reduced infra costs by 35%.";
        $priorDoc = CvDocument::fromLegacy($this->basePayload())->overlayGeneratedMarkdown($priorMarkdown, 'en');
        $priorOutput = ['cv_markdown' => $priorMarkdown, 'headline' => 'Senior Engineer'];

        // Exhaust daily creation quota (1/1) by creating the CV via model.
        $cv = GeneratedCv::create([
            ...$this->basePayload(),
            'user_id' => $user->id,
            'generated_markdown' => $priorMarkdown,
            'form_payload' => $this->basePayload(),
            'document' => $priorDoc->toArray(),
            'ai_status' => AiStatus::Completed,
            'ai_output' => $priorOutput,
            'score_total' => 84,
            'grade' => 'A',
            'scorer_version' => AtsScoringService::SCORER_VERSION,
            'criteria' => [],
        ]);

        // Creation quota is full, yet edit #1 succeeds using the separate edit quota!
        $edit1Payload = $this->basePayload(['summary_input' => 'Edited summary round one with more detail.']);
        $this->withHeader('X-Sirati-Async', '1')
            ->putJson("/api/generated-cvs/{$cv->id}", $edit1Payload)
            ->assertOk()
            ->assertJsonPath('data.ai_status', AiStatus::Queued->value)
            ->assertJsonPath('data.generated_markdown', $priorMarkdown);

        $cv->refresh();
        // While queued, prior good AI markdown, document, and ai_output remain preserved!
        $this->assertSame($priorMarkdown, $cv->generated_markdown);
        $this->assertSame($priorOutput, $cv->ai_output);
        $this->assertSame($priorDoc->toArray(), $cv->document);
        $this->assertSame(1, app(SubscriptionGate::class)->cvEditRegenerationsUsedToday($user));

        // Simulate queued job failing with AiRefusalException -> preserves prior good AI!
        $provider->shouldReceive('generateCv')->once()->andThrow(new AiRefusalException('Refused'));
        (new GenerateCvContentJob($cv->id, $cv->updated_at?->toISOString()))
            ->handle($provider, app(AtsScoringService::class));

        $cv->refresh();
        $this->assertSame(AiStatus::Failed, $cv->ai_status);
        $this->assertSame('Refused', $cv->ai_error);
        $this->assertSame($priorMarkdown, $cv->generated_markdown);
        $this->assertSame($priorOutput, $cv->ai_output);
        $this->assertSame($priorDoc->toArray(), $cv->document);

        // Simulate failed() callback -> also preserves prior good AI!
        (new GenerateCvContentJob($cv->id, $cv->updated_at?->toISOString()))
            ->failed(new RuntimeException('Exhausted retries'));
        $cv->refresh();
        $this->assertSame($priorMarkdown, $cv->generated_markdown);
        $this->assertSame($priorDoc->toArray(), $cv->document);

        // Edit #2 synchronously with AI truncation failure -> still preserves prior good AI!
        Sanctum::actingAs($user);
        $this->flushHeaders();
        $provider->shouldReceive('generateCv')->once()->andThrow(new AiTruncationException);
        $edit2Payload = $this->basePayload(['summary_input' => 'Edited summary round two with sync failure.']);
        $this->putJson("/api/generated-cvs/{$cv->id}", $edit2Payload)
            ->assertOk()
            ->assertJsonPath('data.ai_status', AiStatus::Failed->value)
            ->assertJsonPath('data.generated_markdown', $priorMarkdown);

        $cv->refresh();
        $this->assertSame($priorOutput, $cv->ai_output);
        $this->assertSame($priorDoc->toArray(), $cv->document);
        $this->assertSame(2, app(SubscriptionGate::class)->cvEditRegenerationsUsedToday($user));

        // Edit #3 exceeds daily_cv_edit_regenerations (2) -> 402 paywall!
        $edit3Payload = $this->basePayload(['summary_input' => 'Edited summary round three should hit paywall.']);
        $this->putJson("/api/generated-cvs/{$cv->id}", $edit3Payload)
            ->assertStatus(402)
            ->assertJsonPath('feature', 'daily_cv_edit_quota');
    }

    public function test_content_edit_job_success_updates_document_with_new_ai_output(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $priorMarkdown = "## Professional Summary\nOld summary.\n\n## Experience\n### Junior Dev | Old Co\n2019 - 2021\n- Old bullet.";
        $priorDoc = CvDocument::fromLegacy($this->basePayload())->overlayGeneratedMarkdown($priorMarkdown, 'en');

        $cv = GeneratedCv::create([
            ...$this->basePayload(),
            'user_id' => $user->id,
            'generated_markdown' => $priorMarkdown,
            'form_payload' => $this->basePayload(),
            'document' => $priorDoc->toArray(),
            'ai_status' => AiStatus::Completed,
            'ai_output' => ['cv_markdown' => $priorMarkdown],
            'score_total' => 70,
            'grade' => 'B',
            'scorer_version' => AtsScoringService::SCORER_VERSION,
            'criteria' => [],
        ]);

        Queue::fake([GenerateCvContentJob::class, SendPushNotificationJob::class]);
        $provider = $this->configuredProvider();

        $editedPayload = $this->basePayload([
            'experience_input' => 'Staff Engineer | New Corp | Riyadh | 01/2023 - Present\n- Led distributed storage migration across 12 services.',
        ]);

        $this->withHeader('X-Sirati-Async', '1')
            ->putJson("/api/generated-cvs/{$cv->id}", $editedPayload)
            ->assertOk()
            ->assertJsonPath('data.ai_status', AiStatus::Queued->value);

        $cv->refresh();
        $newMarkdown = "## Professional Summary\nUpdated summary.\n\n## Experience\n### Staff Engineer | New Corp\n01/2023 - Present\n- Led distributed storage migration across 12 services.";
        $provider->shouldReceive('generateCv')->once()->andReturn([
            'cv_markdown' => $newMarkdown,
            'headline' => 'Staff Engineer',
        ]);

        (new GenerateCvContentJob($cv->id, $cv->updated_at?->toISOString()))
            ->handle($provider, app(AtsScoringService::class));

        $cv->refresh();
        $this->assertSame(AiStatus::Completed, $cv->ai_status);
        $this->assertSame($newMarkdown, $cv->generated_markdown);
        $this->assertSame('Staff Engineer', $cv->cvDocument()->experience[0]->title->en);
        $this->assertSame('New Corp', $cv->cvDocument()->experience[0]->company->en);
    }

    public function test_cancel_refunds_fresh_creation_and_aborts_queued_and_in_flight_jobs(): void
    {
        $this->enforceMonetization();
        config(['monetization.free.daily_cv_generations' => 1]);
        Queue::fake([GenerateCvContentJob::class, SendPushNotificationJob::class]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $provider = $this->configuredProvider();

        // Create CV #1 async (consumes 1/1 daily creation quota).
        $createRes = $this->withHeader('X-Sirati-Async', '1')
            ->postJson('/api/generated-cvs', $this->basePayload());
        $createRes->assertCreated()->assertJsonPath('data.ai_status', AiStatus::Queued->value);

        $cv = GeneratedCv::firstOrFail();
        $dispatchedUpdatedAt = $cv->updated_at?->toISOString();
        $gate = app(SubscriptionGate::class);
        $this->assertSame(1, $gate->cvGenerationsUsedToday($user));

        // Stranger cannot cancel.
        Sanctum::actingAs(User::factory()->create());
        $this->postJson("/api/generated-cvs/{$cv->id}/cancel")->assertNotFound();

        // Owner cancels -> refunded, status cancelled, quota restored to 0/1.
        Sanctum::actingAs($user);
        $cancelRes = $this->postJson("/api/generated-cvs/{$cv->id}/cancel");
        $cancelRes->assertOk()
            ->assertJsonPath('refunded', true)
            ->assertJsonPath('data.ai_status', AiStatus::Cancelled->value);

        $this->assertSame(0, $gate->cvGenerationsUsedToday($user));

        // Repeat cancel is idempotent and does not double-refund.
        $this->postJson("/api/generated-cvs/{$cv->id}/cancel")
            ->assertOk()
            ->assertJsonPath('refunded', false)
            ->assertJsonPath('data.ai_status', AiStatus::Cancelled->value);

        // Queued job picking up afterwards exits immediately without calling AI or notifying.
        $provider->shouldNotReceive('generateCv');
        (new GenerateCvContentJob($cv->id, $dispatchedUpdatedAt))
            ->handle($provider, app(AtsScoringService::class));

        // Even a job constructed without expectedUpdatedAt aborts via isCancelled().
        (new GenerateCvContentJob($cv->id))
            ->handle($provider, app(AtsScoringService::class));
        (new GenerateCvContentJob($cv->id))
            ->failed(new RuntimeException('Should not mark cancelled CV failed'));

        $cv->refresh();
        $this->assertSame(AiStatus::Cancelled, $cv->ai_status);
        Queue::assertNotPushed(SendPushNotificationJob::class);

        // User can now create another CV using their refunded daily quota!
        $this->withHeader('X-Sirati-Async', '1')
            ->postJson('/api/generated-cvs', $this->basePayload(['full_name' => 'Second Attempt']))
            ->assertCreated();
        $this->assertSame(1, $gate->cvGenerationsUsedToday($user));
    }

    public function test_cancel_on_edit_regeneration_with_prior_ai_restores_completed_and_refunds_edit_quota(): void
    {
        $this->enforceMonetization();
        config(['monetization.free.daily_cv_edit_regenerations' => 1]);
        Queue::fake([GenerateCvContentJob::class, SendPushNotificationJob::class]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $provider = $this->configuredProvider();

        $priorMarkdown = "## Professional Summary\nExportable prior AI CV.\n\n## Experience\n### Engineer | Acme\n2021 - Present\n- Built systems.";
        $cv = GeneratedCv::create([
            ...$this->basePayload(),
            'user_id' => $user->id,
            'generated_markdown' => $priorMarkdown,
            'form_payload' => $this->basePayload(),
            'document' => CvDocument::fromLegacy($this->basePayload())->overlayGeneratedMarkdown($priorMarkdown, 'en')->toArray(),
            'ai_status' => AiStatus::Completed,
            'ai_output' => ['cv_markdown' => $priorMarkdown],
            'score_total' => 80,
            'grade' => 'A',
            'scorer_version' => AtsScoringService::SCORER_VERSION,
            'criteria' => [],
        ]);

        // Content edit queues job & uses 1/1 edit quota.
        $this->withHeader('X-Sirati-Async', '1')
            ->putJson("/api/generated-cvs/{$cv->id}", $this->basePayload(['summary_input' => 'New edited summary.']))
            ->assertOk()
            ->assertJsonPath('data.ai_status', AiStatus::Queued->value);

        $cv->refresh();
        $dispatchedUpdatedAt = $cv->updated_at?->toISOString();
        $gate = app(SubscriptionGate::class);
        $this->assertSame(1, $gate->cvEditRegenerationsUsedToday($user));

        // Cancel restores Completed (exportable!) and refunds edit quota!
        $this->postJson("/api/generated-cvs/{$cv->id}/cancel")
            ->assertOk()
            ->assertJsonPath('refunded', true)
            ->assertJsonPath('data.ai_status', AiStatus::Completed->value)
            ->assertJsonPath('data.export.ready', true)
            ->assertJsonPath('data.generated_markdown', $priorMarkdown);

        $this->assertSame(0, $gate->cvEditRegenerationsUsedToday($user));

        // Queued job picking up after cancel exits immediately without calling AI or notifying.
        $provider->shouldNotReceive('generateCv');
        (new GenerateCvContentJob($cv->id, $dispatchedUpdatedAt))
            ->handle($provider, app(AtsScoringService::class));

        $cv->refresh();
        $this->assertSame(AiStatus::Completed, $cv->ai_status);
        $this->assertSame($priorMarkdown, $cv->generated_markdown);
        Queue::assertNotPushed(SendPushNotificationJob::class);

        // Also verify mid-flight cancel during an active AI call discards stale output even within the same second.
        Sanctum::actingAs($user);
        $this->withHeader('X-Sirati-Async', '1')
            ->putJson("/api/generated-cvs/{$cv->id}", $this->basePayload(['summary_input' => 'Second edit mid-flight cancel.']))
            ->assertOk();
        $cv->refresh();
        $midFlightUpdatedAt = $cv->updated_at?->toISOString();

        $midFlightProvider = $this->configuredProvider();
        $midFlightProvider->shouldReceive('generateCv')->once()->andReturnUsing(function () use ($cv, $user): array {
            Sanctum::actingAs($user);
            $this->postJson("/api/generated-cvs/{$cv->id}/cancel")
                ->assertOk()
                ->assertJsonPath('refunded', true)
                ->assertJsonPath('data.ai_status', AiStatus::Completed->value);

            return ['cv_markdown' => "## Summary\nStale output that must be discarded."];
        });

        (new GenerateCvContentJob($cv->id, $midFlightUpdatedAt))
            ->handle($midFlightProvider, app(AtsScoringService::class));

        $cv->refresh();
        $this->assertSame(AiStatus::Completed, $cv->ai_status);
        $this->assertSame($priorMarkdown, $cv->generated_markdown);
        $this->assertSame(0, $gate->cvEditRegenerationsUsedToday($user));
        Queue::assertNotPushed(SendPushNotificationJob::class);
    }

    public function test_retry_reruns_ai_on_failed_cv_without_double_charging_and_recharges_when_cancelled(): void
    {
        $this->enforceMonetization();
        config([
            'monetization.free.daily_cv_generations' => 1,
            'monetization.free.daily_cv_edit_regenerations' => 0,
        ]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $provider = $this->configuredProvider();
        $gate = app(SubscriptionGate::class);

        // 1. Failed creation CV: quota 1/1 already used.
        $failedCv = GeneratedCv::create([
            ...$this->basePayload(),
            'user_id' => $user->id,
            'generated_markdown' => '## Summary\nLocal fallback.',
            'form_payload' => $this->basePayload(),
            'ai_status' => AiStatus::Failed,
            'ai_error' => 'Temporary outage',
            'score_total' => 55,
            'grade' => 'C',
            'scorer_version' => AtsScoringService::SCORER_VERSION,
            'criteria' => [],
        ]);

        $this->assertSame(1, $gate->cvGenerationsUsedToday($user));
        $initialCount = GeneratedCv::count();

        // Retry on Failed CV succeeds synchronously on the SAME CV without charging a second quota!
        $provider->shouldReceive('generateCv')->once()->andReturn([
            'cv_markdown' => "## Professional Summary\nRecovered AI summary.\n\n## Experience\n### Engineer | Acme\n2021 - Present\n- Delivered APIs.",
            'headline' => 'Backend Engineer',
        ]);

        $this->postJson("/api/generated-cvs/{$failedCv->id}/retry")
            ->assertOk()
            ->assertJsonPath('data.id', $failedCv->id)
            ->assertJsonPath('data.ai_status', AiStatus::Completed->value);

        $this->assertSame($initialCount, GeneratedCv::count());
        $this->assertSame(1, $gate->cvGenerationsUsedToday($user));

        // 2. Retry on already-Completed CV is a safe no-op.
        $provider->shouldNotReceive('generateCv');
        $this->postJson("/api/generated-cvs/{$failedCv->id}/retry")
            ->assertOk()
            ->assertJsonPath('data.ai_status', AiStatus::Completed->value);

        // 3. Cancelled CV (whose quota was refunded) must re-check & re-charge quota on retry!
        $cancelledUser = User::factory()->create();
        Sanctum::actingAs($cancelledUser);
        $cancelledCv = GeneratedCv::create([
            ...$this->basePayload(),
            'user_id' => $cancelledUser->id,
            'generated_markdown' => '## Summary\nLocal fallback.',
            'form_payload' => $this->basePayload(),
            'ai_status' => AiStatus::Cancelled,
            'score_total' => 55,
            'grade' => 'C',
            'scorer_version' => AtsScoringService::SCORER_VERSION,
            'criteria' => [],
        ]);
        // Refund the initial creation row just like cancelApi does.
        $this->assertTrue($gate->refundQuotaForCv($cancelledCv, isEditRegeneration: false));
        $this->assertSame(0, $gate->cvGenerationsUsedToday($cancelledUser));

        Queue::fake([GenerateCvContentJob::class]);
        $this->withHeader('X-Sirati-Async', '1')
            ->postJson("/api/generated-cvs/{$cancelledCv->id}/retry")
            ->assertOk()
            ->assertJsonPath('data.ai_status', AiStatus::Queued->value);

        $this->assertSame(1, $gate->cvGenerationsUsedToday($cancelledUser));
        Queue::assertPushed(
            GenerateCvContentJob::class,
            fn (GenerateCvContentJob $job): bool => $job->generatedCvId === $cancelledCv->id,
        );
    }

    private function configuredProvider(): Mockery\MockInterface
    {
        $provider = Mockery::mock(CvAiProvider::class);
        $provider->shouldReceive('isConfigured')->andReturnTrue();
        $this->app->instance(CvAiProvider::class, $provider);

        return $provider;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function basePayload(array $overrides = []): array
    {
        return array_merge([
            'full_name' => 'Layla Al-Mansour',
            'email' => 'layla@example.com',
            'phone' => '+966501112233',
            'linkedin' => 'https://linkedin.com/in/layla-mansour',
            'location' => 'Riyadh',
            'target_job_title' => 'Senior Backend Engineer',
            'job_description_input' => null,
            'language' => 'en',
            'summary_input' => 'Backend engineer focused on Laravel APIs and distributed systems.',
            'skills_input' => 'Laravel, PHP, SQL, Redis',
            'experience_input' => 'Senior Backend Engineer | Acme Corp | Riyadh | 03/2021 - Present\n- Built resilient Laravel APIs and improved throughput by 40%.',
            'education_input' => 'BSc Computer Science | King Saud University | 2020',
            'certifications_input' => null,
        ], $overrides);
    }
}
