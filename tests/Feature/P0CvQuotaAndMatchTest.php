<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\CvAiProvider;
use App\Cv\CustomSection;
use App\Cv\CvDocument;
use App\Cv\ExperienceEntry;
use App\Cv\LocalizedText;
use App\Cv\PersonalDetails;
use App\Enums\AiStatus;
use App\Jobs\GenerateCvContentJob;
use App\Jobs\RenderCvPdfJob;
use App\Jobs\SendPushNotificationJob;
use App\Models\GeneratedCv;
use App\Models\JobMatch;
use App\Models\User;
use App\Services\AtsScoringService;
use App\Services\Subscriptions\SubscriptionGate;
use Database\Seeders\CvTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class P0CvQuotaAndMatchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CvTemplateSeeder::class);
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
            'experience_input' => "Senior Backend Engineer | Acme Corp | Riyadh | 03/2021 - Present\n- Built resilient Laravel APIs and improved throughput by 40%.",
            'education_input' => 'BSc Computer Science | King Saud University | 2020',
            'certifications_input' => null,
        ], $overrides);
    }

    private function bindProvider(array $returnValue): void
    {
        $provider = Mockery::mock(CvAiProvider::class);
        $provider->shouldReceive('isConfigured')->andReturnTrue();
        $provider->shouldReceive('generateCv')->andReturn($returnValue);
        $provider->shouldReceive('enhanceFromAnalysis')->andReturn($returnValue);
        $this->app->instance(CvAiProvider::class, $provider);
    }

    public function test_c22_cancel_async_edit_on_completed_cv_with_null_ai_output_restores_completed_and_refunds_edit_quota(): void
    {
        $this->enforceMonetization();
        Queue::fake([GenerateCvContentJob::class, RenderCvPdfJob::class]);
        $this->withoutMiddleware(ThrottleRequests::class);

        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->bindProvider(['cv_markdown' => "## Professional Summary\nUpdated."]);

        $payload = $this->basePayload();
        $cv = GeneratedCv::create([
            ...$payload,
            'user_id' => $user->id,
            'generated_markdown' => "## Professional Summary\nTailored by Job Match.\n\n## Core Skills\nLaravel, PHP",
            'form_payload' => $payload,
            'ai_status' => AiStatus::Completed,
            'ai_output' => null,
            'score_total' => 80,
            'grade' => 'A',
            'scorer_version' => AtsScoringService::SCORER_VERSION,
            'criteria' => [],
        ]);

        $gate = app(SubscriptionGate::class);
        $this->assertSame(1, $gate->cvGenerationsUsedToday($user));

        $edited = $this->basePayload(['skills_input' => 'Laravel, PHP, SQL, Redis, Docker']);
        $this->withHeader('X-Sirati-Async', '1')
            ->putJson("/api/generated-cvs/{$cv->id}", $edited)
            ->assertOk()
            ->assertJsonPath('data.ai_status', AiStatus::Queued->value);

        $this->assertSame(1, $gate->cvGenerationsUsedToday($user));
        $this->assertSame(1, $gate->cvEditRegenerationsUsedToday($user));

        $this->postJson("/api/generated-cvs/{$cv->id}/cancel")
            ->assertOk()
            ->assertJsonPath('refunded', true);

        $cv->refresh();
        $this->assertSame(AiStatus::Completed, $cv->ai_status);
        $this->assertSame(1, $gate->cvGenerationsUsedToday($user));
        $this->assertSame(0, $gate->cvEditRegenerationsUsedToday($user));

        // Invariant: cancelling a brand-new queued CV (no ai_output, no edit row) still cancels and refunds creation quota.
        $newCv = GeneratedCv::create([
            ...$payload,
            'user_id' => $user->id,
            'generated_markdown' => "## Professional Summary\nPlaceholder.",
            'form_payload' => $payload,
            'ai_status' => AiStatus::Queued,
            'ai_output' => null,
            'score_total' => 60,
            'grade' => 'C',
            'scorer_version' => AtsScoringService::SCORER_VERSION,
            'criteria' => [],
        ]);
        $this->assertSame(2, $gate->cvGenerationsUsedToday($user));

        $this->postJson("/api/generated-cvs/{$newCv->id}/cancel")
            ->assertOk()
            ->assertJsonPath('refunded', true);

        $this->assertSame(AiStatus::Cancelled, $newCv->fresh()->ai_status);
        $this->assertSame(1, $gate->cvGenerationsUsedToday($user));
        $this->assertSame(0, $gate->cvEditRegenerationsUsedToday($user));
    }

    public function test_c22_retry_and_cross_day_cancel_respect_prior_edit_regeneration_row(): void
    {
        $this->enforceMonetization();
        config([
            'monetization.free.daily_cv_generations' => 1,
            'monetization.free.daily_cv_edit_regenerations' => 2,
        ]);
        Queue::fake([GenerateCvContentJob::class, RenderCvPdfJob::class]);
        $this->withoutMiddleware(ThrottleRequests::class);

        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->bindProvider(['cv_markdown' => "## Professional Summary\nRetried."]);

        $gate = app(SubscriptionGate::class);
        $payload = $this->basePayload();

        // Cross-day edit: edit started yesterday, cancelled today must still restore Completed without refunding cv_creations.
        $this->travelTo(Carbon::now()->subDay()->endOfDay()->subMinute());
        $cv = GeneratedCv::create([
            ...$payload,
            'user_id' => $user->id,
            'generated_markdown' => "## Professional Summary\nExisting tailored CV.",
            'form_payload' => $payload,
            'ai_status' => AiStatus::Queued,
            'ai_output' => null,
            'score_total' => 75,
            'grade' => 'B',
            'scorer_version' => AtsScoringService::SCORER_VERSION,
            'criteria' => [],
        ]);
        $gate->recordEditRegeneration($user, $cv);
        $this->travelBack();

        $this->postJson("/api/generated-cvs/{$cv->id}/cancel")
            ->assertOk()
            ->assertJsonPath('refunded', false);

        $this->assertSame(AiStatus::Completed, $cv->fresh()->ai_status);

        // Retry from Cancelled with ai_output=null and an unrefunded edit row uses edit quota, not creation quota.
        $todayCv = GeneratedCv::create([
            ...$payload,
            'user_id' => $user->id,
            'generated_markdown' => "## Professional Summary\nExisting tailored CV.",
            'form_payload' => $payload,
            'ai_status' => AiStatus::Cancelled,
            'ai_output' => null,
            'score_total' => 75,
            'grade' => 'B',
            'scorer_version' => AtsScoringService::SCORER_VERSION,
            'criteria' => [],
        ]);
        $gate->recordEditRegeneration($user, $todayCv);

        // Creation quota is exhausted (1/1), yet edit retry must still succeed (1/2 -> 2/2).
        $this->withHeader('X-Sirati-Async', '1')
            ->postJson("/api/generated-cvs/{$todayCv->id}/retry")
            ->assertOk()
            ->assertJsonPath('data.ai_status', AiStatus::Queued->value);

        $this->assertSame(1, $gate->cvGenerationsUsedToday($user));
        $this->assertSame(2, $gate->cvEditRegenerationsUsedToday($user));
    }

    public function test_c23_identical_put_and_patch_while_queued_skip_quota_and_duplicate_dispatch(): void
    {
        $this->enforceMonetization();
        Queue::fake([GenerateCvContentJob::class, RenderCvPdfJob::class]);
        $this->withoutMiddleware(ThrottleRequests::class);

        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->bindProvider(['cv_markdown' => "## Professional Summary\nDone."]);

        $payload = $this->basePayload();
        $cv = GeneratedCv::create([
            ...$payload,
            'user_id' => $user->id,
            'generated_markdown' => "## Professional Summary\nPlaceholder.",
            'form_payload' => $payload,
            'ai_status' => AiStatus::Queued,
            'ai_output' => null,
            'score_total' => 60,
            'grade' => 'C',
            'scorer_version' => AtsScoringService::SCORER_VERSION,
            'criteria' => [],
        ]);

        foreach (['putJson', 'patchJson'] as $method) {
            $this->withHeader('X-Sirati-Async', '1')
                ->{$method}("/api/generated-cvs/{$cv->id}", $payload)
                ->assertOk()
                ->assertJsonPath('data.ai_status', AiStatus::Queued->value);
        }

        $gate = app(SubscriptionGate::class);
        $this->assertSame(0, $gate->cvEditRegenerationsUsedToday($user));
        Queue::assertNotPushed(GenerateCvContentJob::class);
    }

    public function test_c24_sync_store_and_update_fall_back_to_local_template_on_blank_or_identity_only_ai_markdown(): void
    {
        Queue::fake();
        $this->withoutMiddleware(ThrottleRequests::class);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $blankOutputs = [
            'empty' => '',
            'spaces' => '   ',
            'newlines_tabs' => "\n\t  \r\n",
            'identity_only' => "# Layla Al-Mansour\nSenior Backend Engineer\nlayla@example.com",
        ];

        foreach (['en' => '## Professional Summary', 'ar' => '## الملخص المهني'] as $language => $expectedHeading) {
            foreach ($blankOutputs as $label => $markdown) {
                $this->bindProvider(['cv_markdown' => $markdown]);

                $payload = $this->basePayload([
                    'language' => $language,
                    'summary_input' => $language === 'ar' ? 'مهندسة برمجيات بخبرة في تطوير الأنظمة.' : 'Backend engineer with distributed systems experience.',
                ]);

                $createResponse = $this->postJson('/api/generated-cvs', $payload)->assertCreated();
                $created = GeneratedCv::findOrFail($createResponse->json('data.id'));

                $this->assertNotSame('', trim((string) $created->generated_markdown), "store {$language}/{$label}");
                $this->assertStringContainsString($expectedHeading, (string) $created->generated_markdown, "store {$language}/{$label}");

                $edited = [...$payload, 'skills_input' => 'Laravel, PHP, SQL, Redis, Go'];
                $this->putJson("/api/generated-cvs/{$created->id}", $edited)->assertOk();

                $updated = $created->fresh();
                $this->assertNotSame('', trim((string) $updated->generated_markdown), "update {$language}/{$label}");
                $this->assertStringContainsString($expectedHeading, (string) $updated->generated_markdown, "update {$language}/{$label}");
            }
        }
    }

    public function test_c26_regeneration_preserves_custom_sections_and_alternate_language_fields_in_both_directions(): void
    {
        Queue::fake([RenderCvPdfJob::class, SendPushNotificationJob::class]);

        $user = User::factory()->create();

        $cases = [
            [
                'target_lang' => 'ar',
                'alt_lang' => 'en',
                'ai_markdown' => "## الملخص المهني\nملخص عربي محدث.\n\n## المهارات الأساسية\nLaravel, PHP, SQL\n\n## الخبرات العملية\n### مهندسة برمجيات أولى | Acme Corp\n03/2021 - حتى الآن\n- تطوير واجهات برمجة التطبيقات وتحسين الأداء بنسبة 40%.\n\n## التعليم\n### بكالوريوس علوم الحاسب | جامعة الملك سعود\n2020\n\n## المنشورات\nمقال تقني حول الأداء.",
                'ai_headline' => 'مهندسة نظم أولى',
            ],
            [
                'target_lang' => 'en',
                'alt_lang' => 'ar',
                'ai_markdown' => "## Professional Summary\nUpdated English summary.\n\n## Core Skills\nLaravel, PHP, SQL\n\n## Experience\n### Senior Backend Engineer | Acme Corp\n03/2021 - Present\n- Built resilient Laravel APIs and improved throughput by 40%.\n\n## Education\n### BSc Computer Science | King Saud University\n2020\n\n## Publications\nTechnical systems article.",
                'ai_headline' => 'Staff Systems Engineer',
            ],
        ];

        foreach ($cases as $case) {
            $target = $case['target_lang'];
            $alt = $case['alt_lang'];

            $doc = new CvDocument(
                exportLanguage: $target,
                personal: new PersonalDetails(
                    fullName: LocalizedText::make(ar: 'ليلى المنصور', en: 'Layla Al-Mansour'),
                    headline: LocalizedText::make(ar: 'مهندسة برمجيات', en: 'Senior Backend Engineer'),
                    email: 'layla@example.com',
                    phone: '+966501112233',
                    location: LocalizedText::make(ar: 'الرياض', en: 'Riyadh'),
                ),
                summary: LocalizedText::make(ar: 'ملخص عربي قديم', en: 'English summary to preserve'),
                experience: [
                    new ExperienceEntry(
                        company: LocalizedText::make(ar: 'أكمي', en: 'Acme Corp'),
                        title: LocalizedText::make(ar: 'مهندسة خلفية', en: 'Backend Engineer'),
                        location: LocalizedText::make(ar: 'الرياض', en: 'Riyadh'),
                        startDate: '2021-03',
                        isCurrent: true,
                        bullets: [LocalizedText::make(ar: 'بناء واجهات برمجية', en: 'Built resilient APIs')],
                        id: 'exp-1',
                    ),
                ],
                customSections: [
                    new CustomSection(
                        key: 'custom',
                        title: LocalizedText::make(ar: 'الجوائز', en: 'Awards'),
                        body: LocalizedText::make(ar: 'جائزة التميز 2024', en: 'Excellence Award 2024'),
                    ),
                ],
            );

            $payload = $this->basePayload(['language' => $target]);
            $cv = GeneratedCv::create([
                ...$payload,
                'user_id' => $user->id,
                'generated_markdown' => $target === 'ar' ? "## الملخص المهني\nملخص قديم" : "## Professional Summary\nOld summary",
                'form_payload' => $payload,
                'document' => $doc->toArray(),
                'ai_status' => AiStatus::Queued,
                'ai_output' => ['cv_markdown' => 'old'],
                'score_total' => 70,
                'grade' => 'B',
                'scorer_version' => AtsScoringService::SCORER_VERSION,
                'criteria' => [],
            ]);

            $provider = Mockery::mock(CvAiProvider::class);
            $provider->shouldReceive('isConfigured')->andReturnTrue();
            $provider->shouldReceive('generateCv')->once()->andReturn([
                'cv_markdown' => $case['ai_markdown'],
                'headline' => $case['ai_headline'],
            ]);

            (new GenerateCvContentJob($cv->id, $cv->updated_at?->toISOString()))
                ->handle($provider, app(AtsScoringService::class));

            $saved = $cv->fresh()->cvDocument();

            // Active language receives regenerated content.
            $this->assertSame($case['ai_headline'], $saved->personal->headline->{$target}, "target={$target} headline");
            $this->assertStringContainsString(
                $target === 'ar' ? 'ملخص عربي محدث' : 'Updated English summary',
                $saved->summary->{$target},
                "target={$target} summary"
            );

            // Alternate language fields are preserved intact.
            $this->assertSame($doc->personal->fullName->{$alt}, $saved->personal->fullName->{$alt}, "target={$target} fullName.{$alt}");
            $this->assertSame($doc->personal->headline->{$alt}, $saved->personal->headline->{$alt}, "target={$target} headline.{$alt}");
            $this->assertSame($doc->personal->location->{$alt}, $saved->personal->location->{$alt}, "target={$target} location.{$alt}");
            $this->assertSame($doc->summary->{$alt}, $saved->summary->{$alt}, "target={$target} summary.{$alt}");
            $this->assertNotEmpty($saved->experience);
            $this->assertSame($doc->experience[0]->title->{$alt}, $saved->experience[0]->title->{$alt}, "target={$target} experience.title.{$alt}");
            $this->assertSame($doc->experience[0]->company->{$alt}, $saved->experience[0]->company->{$alt}, "target={$target} experience.company.{$alt}");

            // Existing custom section preserved AND new AI custom section appended.
            $this->assertNotNull($saved->customSections);
            $this->assertCount(2, $saved->customSections, "target={$target} custom_sections count");
            $this->assertSame('Awards', $saved->customSections[0]->title->en);
            $this->assertSame('الجوائز', $saved->customSections[0]->title->ar);
            $this->assertSame('Excellence Award 2024', $saved->customSections[0]->body->en);
            $this->assertSame('جائزة التميز 2024', $saved->customSections[0]->body->ar);
        }
    }

    public function test_c28_job_match_scores_requested_language_and_uses_locked_user_subscription_state(): void
    {
        Queue::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
        config(['monetization.job_match.daily_limit' => 20]);

        $user = User::factory()->create(['premium_until' => now()->addMonth()]);
        $doc = new CvDocument(
            exportLanguage: 'en',
            personal: new PersonalDetails(
                fullName: LocalizedText::make(ar: 'أحمد علي', en: 'Ahmed Ali'),
                headline: LocalizedText::make(ar: 'ممرض مسجل', en: 'Software Engineer'),
                email: 'ahmed@example.com',
            ),
            summary: LocalizedText::make(
                ar: 'ممرض مسجل بخبرة في الرعاية السريرية وسلامة المرضى.',
                en: 'Software engineer building PHP and Laravel web APIs.',
            ),
        );

        $cv = GeneratedCv::create([
            'user_id' => $user->id,
            ...$doc->legacySnapshot(),
            'document' => $doc->toArray(),
            'generated_markdown' => $doc->resolve()->toMarkdown(),
            'form_payload' => $doc->legacySnapshot(),
            'ai_status' => AiStatus::Completed,
        ]);

        $scorer = app(AtsScoringService::class);
        $genericJd = 'We are looking for a dedicated professional to join our team.';

        // Scoring invariant across both ar and en requests on the same bilingual CV.
        Sanctum::actingAs($user);
        foreach (['ar' => 'Registered Nurse', 'en' => 'Software Engineer'] as $language => $title) {
            $response = $this->postJson('/api/job-matches', [
                'generated_cv_id' => $cv->id,
                'job_description_input' => $genericJd,
                'target_job_title' => $title,
                'language' => $language,
            ])->assertCreated();

            $match = JobMatch::findOrFail($response->json('data.id'));
            $expected = $scorer->scoreDocument($doc->withExportLanguage($language), null, $genericJd);

            $this->assertSame($expected['category'], $match->category, "language={$language} category");
            $this->assertSame($expected['total'], $match->score_total, "language={$language} score_total");
        }

        $arMatch = JobMatch::where('language', 'ar')->firstOrFail();
        $enMatch = JobMatch::where('language', 'en')->firstOrFail();
        $this->assertNotSame($arMatch->category, $enMatch->category);

        // Post-auth revocation in DB must be rejected with HTTP 402 using the fresh locked User row.
        $staleUser = $user->fresh();
        $this->assertTrue($staleUser->isPremium());
        DB::table('users')->where('id', $user->id)->update(['premium_until' => null]);
        Sanctum::actingAs($staleUser);

        $this->postJson('/api/job-matches', [
            'generated_cv_id' => $cv->id,
            'job_description_input' => 'PHP Laravel backend developer role.',
            'target_job_title' => 'Software Engineer',
            'language' => 'en',
        ])->assertStatus(402);

        // Replay must also fail closed with HTTP 402 after post-auth revocation.
        $this->postJson('/api/job-matches', [
            'generated_cv_id' => $cv->id,
            'job_description_input' => $genericJd,
            'target_job_title' => 'Software Engineer',
            'language' => 'en',
        ], ['Idempotency-Key' => 'post-auth-revoke-check'])->assertStatus(402);
    }
}
