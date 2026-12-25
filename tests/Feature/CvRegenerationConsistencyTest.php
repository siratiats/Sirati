<?php

namespace Tests\Feature;

use App\Contracts\CvAiProvider;
use App\Cv\CustomSection;
use App\Cv\CvDocument;
use App\Cv\LocalizedText;
use App\Enums\AiStatus;
use App\Http\Controllers\GeneratedCvController;
use App\Jobs\GenerateCvContentJob;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Services\Ai\CachedCvAiProvider;
use App\Services\AtsScoringService;
use App\Services\CvImprover\CvImproverSuggestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/** The form, the document and the AI reply of one CV must describe the same version. */
class CvRegenerationConsistencyTest extends TestCase
{
    use RefreshDatabase;

    private const MARKDOWN = "## Professional Summary\nPrior summary.\n\n## Professional Experience\nEngineer | Acme | 2019 – 2023\n- Built APIs.\n\n## Education\nBSc | KSU | 2018";

    private function form(array $overrides = []): array
    {
        return [
            'full_name' => 'Layla Test', 'email' => 'layla@example.com', 'phone' => '+966501112233', 'linkedin' => null, 'location' => 'Riyadh',
            'target_job_title' => 'Engineer', 'job_description_input' => null, 'language' => 'en', 'summary_input' => 'Original summary',
            'skills_input' => 'PHP, SQL', 'experience_input' => "Engineer at Acme, 2019 - 2023.\nBuilt APIs for the billing team and wrote the documentation for it.",
            'education_input' => 'BSc KSU 2018', 'certifications_input' => null, 'languages_input' => null, 'projects_input' => null, 'is_fresh_graduate' => false, ...$overrides,
        ];
    }

    private function completedCv(User $user, array $attributes = []): GeneratedCv
    {
        $form = $this->form();

        return GeneratedCv::create([
            ...array_diff_key($form, array_flip(['languages_input', 'projects_input', 'is_fresh_graduate'])), 'user_id' => $user->id, 'form_payload' => $form,
            'generated_markdown' => self::MARKDOWN, 'document' => CvDocument::fromLegacy($form)->overlayGeneratedMarkdown(self::MARKDOWN, 'en', null, $form)->toArray(),
            'ai_status' => AiStatus::Completed, 'ai_output' => ['cv_markdown' => self::MARKDOWN], 'score_total' => 70, 'grade' => 'B', 'criteria' => [], ...$attributes,
        ]);
    }

    private function provider(): MockInterface
    {
        $provider = Mockery::mock(CvAiProvider::class);
        $provider->shouldReceive('isConfigured')->andReturnTrue();
        $this->app->instance(CvAiProvider::class, $provider);

        return $provider;
    }

    private function edit(GeneratedCv $cv, array $changes, bool $async = true)
    {
        return $this->withHeaders(['X-Sirati-Async' => $async ? '1' : '0'])->putJson("/api/generated-cvs/{$cv->id}", $this->form($changes))->assertOk();
    }

    // ── Cancelled edits ─────────────────────────────────────────────────────────

    #[DataProvider('editProvider')]
    public function test_cancel_restores_the_form_and_the_same_edit_can_be_saved_again(array $edits): void
    {
        Queue::fake();
        Sanctum::actingAs($user = User::factory()->create());
        $this->provider();
        $cv = $this->completedCv($user);
        $before = $cv->fresh();

        foreach ($edits as $edit) {
            $this->edit($cv, $edit)->assertJsonPath('data.ai_status', 'queued');
        }
        $this->postJson("/api/generated-cvs/{$cv->id}/cancel")->assertOk()->assertJsonPath('data.ai_status', 'completed');

        $restored = $cv->fresh();
        foreach ([...array_keys($edits[0]), 'form_payload', 'document', 'generated_markdown'] as $field) {
            $this->assertEquals($before->getAttribute($field) ?? $before->form_payload[$field] ?? null, $restored->getAttribute($field) ?? $restored->form_payload[$field] ?? null, $field);
        }
        $this->assertNull($restored->edit_backup);

        $this->edit($cv, $edits[0])->assertJsonPath('data.ai_status', 'queued');
    }

    public static function editProvider(): array
    {
        return [
            'one field' => [[['summary_input' => 'Edited summary']]],
            'form-only field' => [[['projects_input' => 'Billing portal']]],
            'title and language' => [[['target_job_title' => 'Lead', 'language' => 'ar']]],
            'two edits before cancel' => [[['summary_input' => 'First edit'], ['summary_input' => 'Second edit']]],
        ];
    }

    public function test_a_finished_edit_drops_its_backup_and_is_not_undone_by_a_later_cancel(): void
    {
        Queue::fake();
        Sanctum::actingAs($user = User::factory()->create());
        $provider = $this->provider();
        $provider->shouldReceive('generateCv')->once()->andReturn(['cv_markdown' => self::MARKDOWN]);
        $cv = $this->completedCv($user);

        $this->edit($cv, ['summary_input' => 'Kept edit']);
        (new GenerateCvContentJob($cv->id, $cv->fresh()->updated_at->toISOString()))->handle($provider, app(AtsScoringService::class));
        $this->assertNull($cv->fresh()->edit_backup);

        Sanctum::actingAs($user); // the job clears the auth guards
        $this->edit($cv, ['summary_input' => 'Cancelled edit']);
        $this->postJson("/api/generated-cvs/{$cv->id}/cancel")->assertOk();
        $this->assertSame('Kept edit', $cv->fresh()->summary_input);
    }

    public function test_backup_is_never_sent_to_clients_or_copied(): void
    {
        Queue::fake();
        Sanctum::actingAs($user = User::factory()->create());
        $this->provider();
        $cv = $this->completedCv($user);

        $this->assertArrayNotHasKey('edit_backup', $this->edit($cv, ['summary_input' => 'Edited'])->json('data'));
        $this->assertNotNull($cv->fresh()->edit_backup);
        $this->assertNull($cv->fresh()->duplicateForUser()->edit_backup);
    }

    // ── Bilingual CVs on the synchronous paths ──────────────────────────────────

    #[DataProvider('syncPathProvider')]
    public function test_synchronous_regeneration_keeps_the_other_language_and_custom_sections(string $path): void
    {
        Queue::fake();
        Sanctum::actingAs($user = User::factory()->create());
        $this->provider()->shouldReceive('generateCv')->once()->andReturn(['cv_markdown' => str_replace('Prior', 'Fresh', self::MARKDOWN)]);

        $cv = $this->completedCv($user);
        $document = $cv->cvDocument()->toArray();
        $document['summary']['ar'] = 'ملخص عربي';
        $document['experience'][0]['title']['ar'] = 'مهندسة';
        $document['custom_sections'] = [(new CustomSection(key: 'custom', title: new LocalizedText(ar: 'جوائز', en: 'Awards'), body: new LocalizedText(ar: 'جائزة', en: 'Prize')))->toArray()];
        $cv->update(['document' => $document, 'ai_status' => $path === 'retry' ? AiStatus::Failed : AiStatus::Completed]);

        $path === 'retry'
            ? $this->postJson("/api/generated-cvs/{$cv->id}/retry")->assertOk()
            : $this->edit($cv, ['summary_input' => 'Changed'], async: false);

        $saved = $cv->fresh()->cvDocument();
        $this->assertSame('Fresh summary.', $saved->summary->en);
        $this->assertSame('ملخص عربي', $saved->summary->ar);
        $this->assertSame('مهندسة', $saved->experience[0]->title->ar);
        $this->assertSame('Awards', $saved->customSections[0]->title->en);
    }

    public static function syncPathProvider(): array
    {
        return ['retry' => ['retry'], 'edit' => ['edit']];
    }

    // ── Projects ────────────────────────────────────────────────────────────────

    public function test_ai_projects_replace_the_form_text_but_never_structured_projects(): void
    {
        $markdown = "## Projects\nBilling Portal | Owner\n- Rebuilt invoicing.";
        $form = $this->form(['projects_input' => 'made a billing portal']);
        $base = CvDocument::fromLegacy($form);

        $project = $base->overlayGeneratedMarkdown($markdown, 'en', null, $form)->projects[0];
        $this->assertSame(['Billing Portal', 'Owner', 'Rebuilt invoicing.'], [$project->name->en, $project->role->en, $project->bullets[0]->en]);

        $authored = CvDocument::fromArray([...$base->toArray(), 'projects' => [['id' => 'p1', 'title' => ['en' => 'Mine'], 'url' => 'https://example.com']]]);
        $this->assertSame('Mine', $authored->overlayGeneratedMarkdown($markdown, 'en', null, $form)->projects[0]->name->en);

        foreach (["## Projects\n", '## Summary'."\nText"] as $withoutProjects) {
            $this->assertSame('made a billing portal', $base->overlayGeneratedMarkdown($withoutProjects, 'en', null, $form)->projects[0]->name->en);
        }
    }

    // ── AI cache ────────────────────────────────────────────────────────────────

    #[DataProvider('cachedOperationProvider')]
    public function test_a_changed_capital_line_break_or_digit_is_a_new_request(string $method, callable $call): void
    {
        $texts = ["Engineer at Acme\nBuilt 5 APIs", "engineer at acme\nBuilt 5 APIs", 'Engineer at Acme Built 5 APIs', "Engineer at Acme\nBuilt ٥ APIs"];
        $inner = Mockery::mock(CvAiProvider::class);
        $inner->shouldReceive($method)->times(count($texts))->andReturnUsing(fn (): array => ['reply' => uniqid()]);
        $cached = new CachedCvAiProvider($inner);

        $replies = array_map(fn (string $text): string => $call($cached, $text)['reply'], $texts);
        $this->assertCount(count($texts), array_unique($replies));
        $this->assertSame($replies, array_map(fn (string $text): string => $call($cached, $text)['reply'], $texts), 'an exact repeat is still a hit');
    }

    public static function cachedOperationProvider(): array
    {
        return [
            'generate' => ['generateCv', fn (CachedCvAiProvider $p, string $t): array => $p->generateCv(['experience_input' => $t])],
            'enhance' => ['enhanceFromAnalysis', fn (CachedCvAiProvider $p, string $t): array => $p->enhanceFromAnalysis(['experience_input' => $t])],
            'field' => ['enhanceCvField', fn (CachedCvAiProvider $p, string $t): array => $p->enhanceCvField('experience', $t, 'Engineer', 'en')],
        ];
    }

    // ── Language ────────────────────────────────────────────────────────────────

    public function test_a_few_foreign_words_never_change_the_cv_language(): void
    {
        $english = str_repeat('Backend engineer building billing platforms for regional banks. ', 5);
        $arabic = str_repeat('محاسب يعد الميزانيات ويراجع الحسابات للشركات المتوسطة. ', 5);
        $detect = new ReflectionMethod(GeneratedCvController::class, 'detectLanguage');

        foreach (['en' => [$english, "سارة علي\n".$english, $english.' الرياض'], 'ar' => [$arabic, "Sara Ali\n".$arabic, $arabic.' Excel, SQL, Power BI']] as $language => $texts) {
            foreach ($texts as $text) {
                $this->assertSame($language, $detect->invoke(app(GeneratedCvController::class), $text));
                $this->assertSame($language, app(CvImproverSuggestionService::class)->resolveLanguage($text));
            }
        }
    }
}
