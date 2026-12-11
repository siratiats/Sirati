<?php

namespace Tests\Feature;

use App\Models\CvTemplate;
use App\Models\EducationContent;
use App\Models\JobNews;
use App\Models\User;
use App\Services\Admin\DashboardMetrics;
use App\Services\Admin\DashboardOverviewPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminDashboardBestPracticesTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_EMAIL = 'admin@sirati.test';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.admin.emails' => [self::ADMIN_EMAIL]]);
    }

    public function test_admin_middleware_protects_all_admin_get_routes_from_guests_and_non_admins(): void
    {
        $nonAdmin = User::factory()->create(['email' => 'member@sirati.test']);

        $routes = [
            'admin.index',
            'admin.cv-templates.index',
            'admin.education.index',
            'admin.jobs.index',
            'admin.leads.index',
            'admin.education-waitlist.index',
            'admin.analyses.index',
            'admin.generated-cvs.index',
            'admin.notifications.index',
            'admin.languages.index',
            'admin.labels.index',
            'admin.health.index',
            'admin.users.index',
        ];

        foreach ($routes as $name) {
            $this->app['auth']->forgetGuards();
            $this->get(route($name))->assertRedirect(route('login'));

            $this->actingAs($nonAdmin)->get(route($name))->assertForbidden();
        }
    }

    public function test_admin_security_headers_and_strict_script_csp_are_present(): void
    {
        $admin = User::factory()->create(['email' => self::ADMIN_EMAIL]);

        $loginResponse = $this->get(route('admin.login'));
        $loginResponse->assertOk()
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'same-origin')
            ->assertSee('css/admin.css');

        $csp = (string) $loginResponse->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("script-src 'self'", $csp);
        $this->assertMatchesRegularExpression("/script-src\s+'self'\s*;/", $csp);

        $dashboardResponse = $this->actingAs($admin)->get(route('admin.index'));
        $dashboardResponse->assertOk()
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'same-origin');

        $dashCsp = (string) $dashboardResponse->headers->get('Content-Security-Policy');
        $this->assertMatchesRegularExpression("/script-src\s+'self'\s*;/", $dashCsp);
    }

    public function test_template_and_education_search_queries_group_or_clauses_and_escape_wildcards(): void
    {
        $admin = User::factory()->create(['email' => self::ADMIN_EMAIL]);

        CvTemplate::create([
            'slug' => 'modern-active-100',
            'name_ar' => 'حديث نشط',
            'name_en' => 'Modern 100% Active',
            'renderer_key' => 'ats_classic',
            'language_direction' => 'both',
            'is_active' => true,
            'is_default' => true,
            'sort_order' => 1,
        ]);

        // Matches the FIRST branch (`name_en LIKE ...`) but is inactive (`is_active = false`).
        // Previously ungrouped ORs leaked inactive rows when `template_status=active` was set.
        CvTemplate::create([
            'slug' => 'modern-inactive-hidden',
            'name_ar' => 'حديث معطل',
            'name_en' => 'Modern Inactive Secret',
            'renderer_key' => 'ats_classic',
            'language_direction' => 'both',
            'is_active' => false,
            'is_default' => false,
            'sort_order' => 2,
        ]);

        $this->actingAs($admin)->get(route('admin.cv-templates.index', [
            'template_q' => 'Modern',
            'template_status' => 'active',
        ]))
            ->assertOk()
            ->assertSee('Modern 100% Active')
            ->assertDontSee('Modern Inactive Secret');

        // Literal `%` search should not match unrelated titles without `%`.
        CvTemplate::create([
            'slug' => 'plain-classic',
            'name_ar' => 'كلاسيك',
            'name_en' => 'Plain Classic',
            'renderer_key' => 'ats_classic',
            'language_direction' => 'both',
            'is_active' => true,
            'is_default' => false,
            'sort_order' => 3,
        ]);

        $this->actingAs($admin)->get(route('admin.cv-templates.index', [
            'template_q' => '100%',
            'template_status' => 'active',
        ]))
            ->assertOk()
            ->assertSee('Modern 100% Active')
            ->assertDontSee('Plain Classic');

        EducationContent::create([
            'language' => 'en',
            'type' => 'study',
            'title' => 'SQL Optimization Guide',
            'body' => 'Indexes and aggregates.',
            'is_published' => true,
            'is_featured' => false,
            'sort_order' => 1,
        ]);
        EducationContent::create([
            'language' => 'en',
            'type' => 'study',
            'title' => 'SQL Draft Hidden',
            'body' => 'Unpublished draft.',
            'is_published' => false,
            'is_featured' => false,
            'sort_order' => 2,
        ]);

        $this->actingAs($admin)->get(route('admin.education.index', [
            'education_q' => 'SQL',
            'education_published' => '1',
        ]))
            ->assertOk()
            ->assertSee('SQL Optimization Guide')
            ->assertDontSee('SQL Draft Hidden');
    }

    public function test_grant_and_revoke_premium_write_audit_logs_and_roll_back_atomically(): void
    {
        $admin = User::factory()->create(['email' => self::ADMIN_EMAIL]);
        $target = User::factory()->create(['email' => 'target@sirati.test', 'is_premium' => false, 'premium_until' => null]);

        $this->actingAs($admin)
            ->post(route('admin.users.grant-premium', $target), [
                'days' => 14,
                'reason' => 'QA grant test',
            ])
            ->assertRedirect();

        $target->refresh();
        $this->assertTrue($target->isPremium());
        $this->assertDatabaseHas('subscription_audit_logs', [
            'user_id' => $target->id,
            'admin_id' => $admin->id,
            'action' => 'grant',
            'reason' => 'QA grant test',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.users.revoke-premium', $target), [
                'reason' => 'QA revoke test',
            ])
            ->assertRedirect();

        $target->refresh();
        $this->assertFalse($target->isPremium());
        $this->assertDatabaseHas('subscription_audit_logs', [
            'user_id' => $target->id,
            'admin_id' => $admin->id,
            'action' => 'revoke',
            'reason' => 'QA revoke test',
        ]);
    }

    public function test_health_endpoints_reject_malformed_job_ids(): void
    {
        $admin = User::factory()->create(['email' => self::ADMIN_EMAIL]);

        $this->actingAs($admin)->post('/admin/health/failed-jobs/bad$id/retry')->assertNotFound();
        $this->actingAs($admin)->post('/admin/health/failed-jobs/bad.id/forget')->assertNotFound();
    }

    public function test_jobs_summary_aggregate_matches_exact_status_combinations(): void
    {
        $admin = User::factory()->create(['email' => self::ADMIN_EMAIL]);
        $today = today();

        // Active (published, valid range includes today)
        JobNews::create([
            'language' => 'en', 'title' => 'Active Job', 'body' => 'Details',
            'is_published' => true, 'valid_from' => $today->copy()->subDay(), 'valid_until' => $today->copy()->addDay(),
            'source' => 'manual', 'source_row_key' => 'SUM-1',
        ]);
        // Expired
        JobNews::create([
            'language' => 'en', 'title' => 'Expired Job', 'body' => 'Details',
            'is_published' => true, 'valid_until' => $today->copy()->subDay(),
            'source' => 'manual', 'source_row_key' => 'SUM-2',
        ]);
        // Future
        JobNews::create([
            'language' => 'en', 'title' => 'Future Job', 'body' => 'Details',
            'is_published' => true, 'valid_from' => $today->copy()->addDays(2), 'valid_until' => $today->copy()->addDays(10),
            'source' => 'manual', 'source_row_key' => 'SUM-3',
        ]);
        // Draft (even with valid dates, should NOT count as active)
        JobNews::create([
            'language' => 'en', 'title' => 'Draft Job', 'body' => 'Details',
            'is_published' => false, 'valid_from' => $today->copy()->subDay(), 'valid_until' => $today->copy()->addDay(),
            'source' => 'manual', 'source_row_key' => 'SUM-4',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.jobs.index'));
        $response->assertOk();

        $summary = $response->viewData('jobNewsSummary');
        $this->assertSame([
            'total' => 4,
            'active' => 1,
            'expired' => 1,
            'future' => 1,
            'draft' => 1,
        ], $summary);
    }

    public function test_dashboard_overview_presenter_triggers_alerts_at_exact_boundaries(): void
    {
        $presenter = new DashboardOverviewPresenter;

        $belowThresholds = $presenter->present([
            'queue' => ['failed' => 0],
            'jobs_pipeline' => ['available' => true, 'daily_budget_used' => 89, 'daily_budget_limit' => 100],
            'pipeline' => ['available' => true, 'failure_rate' => 5.0],
        ], '7d', '2026-12-01', '2026-12-07');

        $this->assertSame([], $belowThresholds['attentionAlerts']);

        $atThresholds = $presenter->present([
            'queue' => ['failed' => 1],
            'jobs_pipeline' => ['available' => true, 'daily_budget_used' => 90, 'daily_budget_limit' => 100],
            'pipeline' => ['available' => true, 'failure_rate' => 5.1],
        ], '7d', '2026-12-01', '2026-12-07');

        $this->assertCount(3, $atThresholds['attentionAlerts']);
        $this->assertSame('danger', $atThresholds['attentionAlerts'][0]['severity']);
        $this->assertSame('warning', $atThresholds['attentionAlerts'][1]['severity']);
        $this->assertSame('warning', $atThresholds['attentionAlerts'][2]['severity']);
    }

    public function test_rendered_admin_views_have_no_inline_handlers_or_executable_inline_scripts(): void
    {
        $admin = User::factory()->create(['email' => self::ADMIN_EMAIL]);

        $loginHtml = $this->get(route('admin.login'))->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/\bon(click|submit)\s*=/i', $loginHtml);
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)(?![^>]*type=["\']application\/json["\'])[^>]*>/i', $loginHtml);

        $pages = [
            'admin.index',
            'admin.jobs.index',
            'admin.cv-templates.index',
            'admin.education.index',
            'admin.notifications.index',
            'admin.languages.index',
            'admin.labels.index',
            'admin.analyses.index',
            'admin.generated-cvs.index',
            'admin.leads.index',
        ];

        foreach ($pages as $routeName) {
            $html = $this->actingAs($admin)->get(route($routeName))->assertOk()->getContent();
            $this->assertDoesNotMatchRegularExpression('/\bon(click|submit)\s*=/i', $html, "Inline event handler found on {$routeName}");
            $this->assertDoesNotMatchRegularExpression(
                '/<script(?![^>]*\bsrc=)(?![^>]*type=["\']application\/json["\'])[^>]*>/i',
                $html,
                "Executable inline <script> found on {$routeName}"
            );
        }
    }

    public function test_admin_shell_compiles_heading_fallback_without_literal_yield(): void
    {
        $compiled = app('blade.compiler')->compileString(
            "<h1>@hasSection('admin_heading') @yield('admin_heading') @else @yield('admin_title', 'Admin') @endif</h1>"
        );

        $this->assertStringNotContainsString('@yield', $compiled);

        $admin = User::factory()->create(['email' => self::ADMIN_EMAIL]);
        $html = $this->actingAs($admin)->get(route('admin.health.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('@yield(', $html);
    }

    public function test_health_endpoints_handle_failed_jobs_table_without_uuid_and_clear_dashboard_cache(): void
    {
        $admin = User::factory()->create(['email' => self::ADMIN_EMAIL]);

        config(['queue.failed.driver' => 'database']);
        Schema::dropIfExists('failed_jobs');
        Schema::create('failed_jobs', function ($table): void {
            $table->id();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });

        try {
            $id = DB::table('failed_jobs')->insertGetId([
                'connection' => 'sync',
                'queue' => 'default',
                'payload' => json_encode(['uuid' => (string) Str::uuid(), 'displayName' => 'App\\Jobs\\SampleJob']),
                'exception' => 'RuntimeException: boom',
                'failed_at' => now(),
            ]);

            // Non-numeric ID on a non-UUID table must report an error redirect, never HTTP 500.
            $this->actingAs($admin)
                ->post(route('admin.health.failed.retry', 'nonexistent-key'))
                ->assertRedirect(route('admin.health.index'))
                ->assertSessionHas('error');

            Cache::put(DashboardMetrics::cacheKey('7d'), ['stale' => true], 60);
            $this->assertTrue(Cache::has(DashboardMetrics::cacheKey('7d')));

            $this->actingAs($admin)
                ->post(route('admin.health.failed.forget', (string) $id))
                ->assertRedirect(route('admin.health.index'))
                ->assertSessionHas('status');

            $this->assertFalse(Cache::has(DashboardMetrics::cacheKey('7d')));
            $this->assertDatabaseCount('failed_jobs', 0);
        } finally {
            Schema::dropIfExists('failed_jobs');
            Schema::create('failed_jobs', function ($table): void {
                $table->id();
                $table->string('uuid')->unique();
                $table->text('connection');
                $table->text('queue');
                $table->longText('payload');
                $table->longText('exception');
                $table->timestamp('failed_at')->useCurrent();
            });
        }
    }

    public function test_users_index_escapes_sql_wildcards_literally(): void
    {
        $admin = User::factory()->create(['email' => self::ADMIN_EMAIL, 'name' => 'Root Admin']);
        User::factory()->create(['name' => 'Alpha 100% Dev', 'email' => 'alpha@sirati.test']);
        User::factory()->create(['name' => 'Beta Regular', 'email' => 'beta@sirati.test']);

        $this->actingAs($admin)
            ->get(route('admin.users.index', ['q' => '100%']))
            ->assertOk()
            ->assertSee('Alpha 100% Dev')
            ->assertDontSee('Beta Regular');
    }

    public function test_dashboard_metrics_generated_at_uses_current_time_on_historical_custom_range(): void
    {
        Carbon::setTestNow('2026-12-11 15:00:00');
        try {
            $computed = app(DashboardMetrics::class)->compute('custom', null, '2026-10-01', '2026-10-07');
            $this->assertSame('2026-12-11 15:00:00', $computed['generated_at']->toDateTimeString());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_cv_template_ajax_create_returns_complete_edit_dialog_and_handles_derived_slug_collision(): void
    {
        $admin = User::factory()->create(['email' => self::ADMIN_EMAIL]);

        $response = $this->actingAs($admin)->postJson(route('admin.cv-templates.store'), [
            'name_ar' => 'قالب عربي فقط',
            'name_en' => 'Arabic Only Classic',
            'renderer_key' => 'classic_rtl',
            'language_direction' => 'rtl',
            'supported_languages' => ['ar'],
            'supported_sections' => ['summary', 'experience', 'education'],
            'is_active' => '1',
        ]);

        $response->assertCreated();
        $dialogHtml = (string) $response->json('dialog_html');

        $this->assertStringContainsString('name="supported_sections[]" value="experience" checked', $dialogHtml);
        $this->assertStringContainsString('name="supported_sections[]" value="education" checked', $dialogHtml);
        $this->assertMatchesRegularExpression('/name="supported_languages\[\]" value="en"(?! checked)/', $dialogHtml);

        // Creating another template with same English name and blank slug must return 422, not 500.
        $this->actingAs($admin)->postJson(route('admin.cv-templates.store'), [
            'name_ar' => 'نسخة مكررة',
            'name_en' => 'Arabic Only Classic',
            'slug' => '',
            'renderer_key' => 'classic_rtl',
            'language_direction' => 'rtl',
            'supported_languages' => ['ar'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['slug']);
    }
}
