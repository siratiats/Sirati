<?php

namespace Tests\Feature;

use App\Enums\AiStatus;
use App\Models\CvAnalysis;
use App\Models\CvTemplate;
use App\Models\EducationContent;
use App\Models\JobNews;
use App\Models\User;
use App\Services\AtsScoringService;
use Database\Seeders\JobNewsSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionClassConstant;
use Tests\TestCase;

class Wave4RestFixesTest extends TestCase
{
    use RefreshDatabase;

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();

        return new DOMXPath($dom);
    }

    private function makeAdmin(): User
    {
        $admin = User::factory()->create(['email' => 'admin@sirati.test']);
        config(['services.admin.emails' => ['admin@sirati.test']]);

        return $admin;
    }

    public function test_modified_js_files_pass_node_syntax_check_and_invariants(): void
    {
        $jsFiles = [
            public_path('js/admin.js'),
            public_path('js/admin-labels.js'),
            public_path('js/admin-notifications.js'),
            public_path('js/sirati.js'),
        ];

        foreach ($jsFiles as $file) {
            $output = [];
            $code = 0;
            exec('node --check '.escapeshellarg($file).' 2>&1', $output, $code);
            $this->assertSame(0, $code, "node --check failed for {$file}: ".implode("\n", $output));
        }

        $adminJs = (string) file_get_contents(public_path('js/admin.js'));
        $this->assertStringContainsString('X-CSRF-TOKEN', $adminJs);
        $this->assertStringContainsString('showAjaxFieldErrors', $adminJs);
        $this->assertStringContainsString('getBoundingClientRect', $adminJs);
        $this->assertStringContainsString('JSON.parse(wrap.dataset.chart', $adminJs);
        $this->assertMatchesRegularExpression('/try\s*\{[^}]*JSON\.parse\(wrap\.dataset\.chart/s', $adminJs);

        $labelsJs = (string) file_get_contents(public_path('js/admin-labels.js'));
        $this->assertStringContainsString('result.data.discarded', $labelsJs);
        $this->assertStringNotContainsString('bumpDraftCount(-1)', $labelsJs);
        $this->assertStringContainsString('if (warn) warn.hidden = !over;', $labelsJs);
        $this->assertMatchesRegularExpression('/saveAllChanged\s*=\s*async\s*\(\)\s*=>\s*\{.*try\s*\{.*catch.*finally\s*\{\s*refreshDirty\(\);/s', $labelsJs);

        $siratiJs = (string) file_get_contents(public_path('js/sirati.js'));
        $this->assertStringNotContainsString('data-ajax-form', $siratiJs);
        $this->assertStringNotContainsString('data-admin-menu-toggle', $siratiJs);
        $this->assertStringNotContainsString('data-check-all', $siratiJs);
        $this->assertStringContainsString("window.addEventListener('pageshow', reset)", $siratiJs);
        $this->assertStringContainsString('window.clearInterval(timer)', $siratiJs);
    }

    public function test_admin_cv_templates_and_jobs_keep_ajax_targets_when_empty_and_use_shared_partials(): void
    {
        $admin = $this->makeAdmin();

        // Empty state MUST still expose AJAX target containers so AJAX creation preserves toasts.
        $templatesEmptyXpath = $this->xpath(
            $this->actingAs($admin)->get(route('admin.cv-templates.index'))->assertOk()->getContent()
        );
        $this->assertSame(1, $templatesEmptyXpath->query('//tbody[@id="cv-template-tbody"]')->length);
        $this->assertSame(1, $templatesEmptyXpath->query('//div[@id="cv-template-dialogs"]')->length);
        $this->assertSame(1, $templatesEmptyXpath->query('//*[@id="cv-template-empty"]')->length);

        $jobsEmptyXpath = $this->xpath(
            $this->actingAs($admin)->get(route('admin.jobs.index'))->assertOk()->getContent()
        );
        $this->assertSame(1, $jobsEmptyXpath->query('//tbody[@id="job-news-tbody"]')->length);
        $this->assertSame(1, $jobsEmptyXpath->query('//div[@id="job-dialogs"]')->length);
        $this->assertSame(1, $jobsEmptyXpath->query('//*[@id="job-news-empty"]')->length);

        // Non-empty state must reuse partials so SSR and AJAX rows never drift.
        CvTemplate::create([
            'name_ar' => 'قالب كلاسيكي',
            'name_en' => 'Classic Template',
            'slug' => 'classic-test',
            'renderer_key' => 'ats_classic_professional',
            'language_direction' => 'both',
            'supported_languages' => ['ar', 'en'],
            'supported_sections' => ['summary', 'skills'],
            'color_tokens' => ['primary' => '#1f2937', 'accent' => '#2563eb'],
            'is_active' => true,
            'is_default' => true,
            'sort_order' => 0,
        ]);

        JobNews::create([
            'language' => 'en',
            'title' => 'Sheet Synced Engineer',
            'company' => 'Acme Co',
            'location' => 'Riyadh',
            'body' => 'Job description text',
            'source' => 'google_sheet',
            'is_published' => true,
        ]);
        JobNews::create([
            'language' => 'en',
            'title' => 'Excel Imported Analyst',
            'company' => 'Beta Co',
            'location' => 'Jeddah',
            'body' => 'Job description text',
            'source' => 'excel_upload',
            'is_published' => true,
        ]);

        EducationContent::create([
            'language' => 'en',
            'type' => 'study',
            'title' => 'ATS Basics',
            'body' => 'Guide body',
            'is_published' => true,
            'is_featured' => false,
            'sort_order' => 0,
        ]);

        $templatesXpath = $this->xpath(
            $this->actingAs($admin)->get(route('admin.cv-templates.index'))->assertOk()->getContent()
        );
        $this->assertSame(1, $templatesXpath->query('//tr[@data-admin-row="cv-template"]')->length);
        $this->assertSame(1, $templatesXpath->query('//*[@data-default-template-badge]')->length);
        $closeBtn = $templatesXpath->query('//dialog[starts-with(@id, "cv-template-edit-")]//button[@data-close-dialog and contains(@class, "drawer-close")]');
        $this->assertSame(1, $closeBtn->length);
        $this->assertSame('Close', trim($closeBtn->item(0)->textContent));

        $jobsHtml = $this->actingAs($admin)->get(route('admin.jobs.index'))->assertOk()->getContent();
        $jobsXpath = $this->xpath($jobsHtml);
        $this->assertSame(2, $jobsXpath->query('//tr[@data-admin-row="job-news"]')->length);
        $this->assertStringContainsString('badge-info', $jobsHtml);
        $this->assertStringContainsString('badge-success', $jobsHtml);

        $bulkSelect = $jobsXpath->query('//select[@name="action" and @form="jobs-bulk-form"]');
        $this->assertSame(1, $bulkSelect->length);
        $this->assertNotSame('', trim($bulkSelect->item(0)->getAttribute('aria-label')));

        $rowChecks = $jobsXpath->query('//input[contains(@class, "job-row-check")]');
        $this->assertSame(2, $rowChecks->length);
        foreach ($rowChecks as $check) {
            $this->assertNotSame('', trim($check->getAttribute('aria-label')));
        }

        $jobCloseBtns = $jobsXpath->query('//dialog[starts-with(@id, "job-edit-")]//button[@data-close-dialog and contains(@class, "drawer-close")]');
        $this->assertSame(2, $jobCloseBtns->length);
        foreach ($jobCloseBtns as $btn) {
            $this->assertSame('Close', trim($btn->getAttribute('aria-label')));
        }

        $eduXpath = $this->xpath(
            $this->actingAs($admin)->get(route('admin.education.index'))->assertOk()->getContent()
        );
        $this->assertSame(1, $eduXpath->query('//tr[@data-admin-row="education-content"]')->length);

        $notifXpath = $this->xpath(
            $this->actingAs($admin)->get(route('admin.notifications.index'))->assertOk()->getContent()
        );
        $liveRegion = $notifXpath->query('//*[@data-recipient-preview]');
        $this->assertSame(1, $liveRegion->length);
        $this->assertSame('polite', $liveRegion->item(0)->getAttribute('aria-live'));
        $this->assertSame('true', $liveRegion->item(0)->getAttribute('aria-atomic'));
    }

    public function test_generated_cv_create_has_valid_aria_invalid_no_nested_label_and_loading_form(): void
    {
        $user = User::factory()->create();
        $html = $this->actingAs($user)
            ->get(route('generated-cvs.create'))
            ->assertOk()
            ->getContent();

        $xpath = $this->xpath($html);

        // No empty or whitespace-padded aria-invalid attributes when no errors exist.
        $invalidAttrs = $xpath->query('//*[@aria-invalid]');
        $this->assertSame(0, $invalidAttrs->length, 'No field should carry aria-invalid when validation has no errors.');

        // Form prevents duplicate submission with data-loading-form and submit button uses data-loading-button.
        $this->assertSame(1, $xpath->query('//form[@data-loading-form]')->length);
        $this->assertSame(1, $xpath->query('//form[@data-loading-form]//button[@type="submit" and @data-loading-button]')->length);

        // Skill builder must not be nested inside a <label>.
        $this->assertSame(0, $xpath->query('//label//*[@data-skill-builder]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-skill-builder]')->length);

        // Uses replaceChildren() instead of innerHTML = ''.
        $this->assertStringContainsString('list.replaceChildren()', $html);
        $this->assertStringNotContainsString("list.innerHTML = ''", $html);
    }

    public function test_analyses_show_handles_zero_max_criterion_without_division_by_zero(): void
    {
        $user = User::factory()->create();
        $analysis = CvAnalysis::create([
            'user_id' => $user->id,
            'target_job_title' => 'Data Analyst',
            'input_method' => 'paste',
            'resume_text' => 'SQL Python Power BI dashboard reporting experience.',
            'score_total' => 75,
            'grade' => 'B',
            'criteria' => [
                ['label' => 'Legacy Zero Max', 'score' => 5, 'max' => 0],
                ['label' => 'Keywords', 'score' => 15, 'max' => 20],
            ],
            'strengths' => [],
            'weaknesses' => [],
            'keywords_found' => [],
            'keywords_missing' => [],
            'quick_wins' => [],
            'ai_status' => AiStatus::NotConfigured,
        ]);

        $this->actingAs($user)
            ->get(route('analyses.show', $analysis))
            ->assertOk()
            ->assertSee('width: 0%', false)
            ->assertSee('width: 75%', false);
    }

    public function test_public_jobs_search_has_aria_label_and_deep_link_hook_is_wired(): void
    {
        $job = JobNews::create([
            'language' => 'en',
            'title' => 'Backend Laravel Engineer',
            'company' => 'Siratie',
            'location' => 'Riyadh',
            'body' => 'Build reliable APIs and services.',
            'source' => 'manual',
            'is_published' => true,
            'published_at' => now(),
        ]);

        $indexXpath = $this->xpath(
            $this->get('/jobs')->assertOk()->getContent()
        );
        $searchInput = $indexXpath->query('//input[@type="search" and @name="q"]');
        $this->assertSame(1, $searchInput->length);
        $this->assertNotSame('', trim($searchInput->item(0)->getAttribute('aria-label')));

        $showHtml = $this->get($job->publicPath())->assertOk()->getContent();
        $showXpath = $this->xpath($showHtml);
        $appOpen = $showXpath->query('//a[@data-app-open and starts-with(@data-scheme, "sirati://")]');
        $this->assertSame(1, $appOpen->length);
        $this->assertStringContainsString("querySelectorAll('[data-app-open][data-scheme]')", $showHtml);
    }

    public function test_job_news_seeder_uses_only_valid_ats_categories_and_sql_seed_marked_deprecated(): void
    {
        $const = new ReflectionClassConstant(AtsScoringService::class, 'JOB_KEYWORDS');
        $validCategories = array_keys($const->getValue());

        $source = (string) file_get_contents(database_path('seeders/JobNewsSeeder.php'));
        preg_match_all("/'category'\s*=>\s*'([^']+)'/", $source, $matches);
        $this->assertNotEmpty($matches[1]);
        foreach ($matches[1] as $category) {
            $this->assertContains($category, $validCategories, "Invalid JobNewsSeeder category fallback '{$category}'.");
        }
        $this->assertStringNotContainsString("'category' => 'tech'", $source);

        $this->seed(JobNewsSeeder::class);
        $this->assertGreaterThan(0, JobNews::count());

        $sql = (string) file_get_contents(database_path('seeders/job_titles_seed.sql'));
        $this->assertStringStartsWith('-- DEPRECATED:', $sql);
        $this->assertStringContainsString('JobTitleSeeder', $sql);
    }

    public function test_welcome_view_has_real_links_no_inline_onclick_no_base64_logo_and_accessible_lang_toggle(): void
    {
        $html = view('welcome')->render();
        $xpath = $this->xpath($html);

        $this->assertStringNotContainsString('LOGO_B64', $html);
        $this->assertStringNotContainsString('data:image/png;base64,', $html);

        foreach (['themeBtn', 'langBtn'] as $id) {
            $btn = $xpath->query("//*[@id='{$id}']");
            $this->assertSame(1, $btn->length);
            $this->assertSame('', $btn->item(0)->getAttribute('onclick'));
            $this->assertNotSame('', trim($btn->item(0)->getAttribute('aria-label')));
        }

        $deadLinks = $xpath->query('//a[(contains(@class, "btn-store") or contains(@class, "btn-dl") or contains(@class, "social-card")) and @href="#"]');
        $this->assertSame(0, $deadLinks->length);
        $this->assertStringContainsString('mailto:info@siratie.com', $html);
        $this->assertStringContainsString((string) config('services.mobile_links.ios_app_store_url'), $html);
        $this->assertStringContainsString((string) config('services.mobile_links.android_play_url'), $html);
    }
}
