<?php

namespace Tests\Feature;

use App\Models\JobNews;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FormValidationBestPracticesTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_login_is_rate_limited_after_five_attempts(): void
    {
        config(['services.admin.emails' => ['admin@sirati.test']]);
        $user = User::factory()->create(['email' => 'admin@sirati.test']);

        for ($i = 0; $i < 5; $i++) {
            $this->post('/admin/login', [
                'email' => $user->email,
                'password' => 'wrong-password',
            ])->assertSessionHasErrors('email');
        }

        $this->post('/admin/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])->assertStatus(429);
    }

    public function test_landing_leads_throttles_and_rejects_honeypot_submissions(): void
    {
        // Honeypot filled -> 422 validation error, nothing saved.
        $this->postJson('/landing-leads', [
            'full_name' => 'Spam Bot',
            'email' => 'bot@example.com',
            'role_interest' => 'both',
            'website' => 'https://spam.example.com',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('website');

        $this->assertDatabaseCount('landing_leads', 0);

        // Rate limit: 5 requests pass, 6th hits 429.
        for ($i = 0; $i < 4; $i++) {
            $this->post('/landing-leads', [
                'full_name' => "Visitor {$i}",
                'email' => "visitor-{$i}@example.com",
                'role_interest' => 'create',
            ])->assertRedirect(route('landing'));
        }

        $this->post('/landing-leads', [
            'full_name' => 'Visitor 5',
            'email' => 'visitor-5@example.com',
            'role_interest' => 'create',
        ])->assertStatus(429);
    }

    public function test_external_urls_and_linkedin_reject_unsafe_uri_schemes(): void
    {
        config(['services.admin.emails' => ['admin@sirati.test']]);
        $admin = User::factory()->create(['email' => 'admin@sirati.test']);

        foreach (['javascript:alert(1)', 'ftp://example.com/job', 'file:///etc/passwd'] as $unsafe) {
            $this->actingAs($admin)
                ->postJson(route('admin.job-news.store'), [
                    'language' => 'en',
                    'title' => 'Engineer',
                    'body' => 'Details',
                    'url' => $unsafe,
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('url');

            $this->actingAs($admin)
                ->postJson(route('admin.job-news.store'), [
                    'language' => 'en',
                    'title' => 'Engineer',
                    'body' => 'Details',
                    'apply_url' => $unsafe,
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('apply_url');

            $this->actingAs($admin)
                ->postJson(route('admin.notifications.send'), [
                    'title' => 'Alert',
                    'body' => 'Body',
                    'audience' => 'all',
                    'action_type' => 'url',
                    'action_url' => $unsafe,
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('action_url');
        }

        // GeneratedCv allows schemeless "linkedin.com/in/..." and https URLs,
        // but rejects javascript:/data:/file: schemes.
        Sanctum::actingAs($admin);
        foreach (['javascript:alert(1)', 'data:text/html,<script>1</script>', 'file:///etc/passwd'] as $unsafe) {
            $this->postJson('/api/generated-cvs', [
                'full_name' => 'Salem',
                'email' => 'salem@example.com',
                'phone' => '+966501234567',
                'linkedin' => $unsafe,
                'target_job_title' => 'Developer',
                'language' => 'en',
                'skills_input' => 'PHP, Laravel',
                'experience_input' => str_repeat('Built production Laravel APIs and queues. ', 4),
                'education_input' => 'BSc Computer Science',
            ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('linkedin');
        }
    }

    public function test_cv_analysis_bounds_resume_text_and_requires_source(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        // Neither resume_text nor resume_file -> 422 on resume_text.
        $this->postJson('/api/cv-analyses', [
            'target_job_title' => 'Backend Engineer',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('resume_text');

        // Exceeding 50,000 chars -> 422 on resume_text.
        $this->postJson('/api/cv-analyses', [
            'target_job_title' => 'Backend Engineer',
            'resume_text' => str_repeat('a', 50001),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('resume_text');
    }

    public function test_admin_store_endpoints_handle_explicit_null_booleans_and_bulk_limit(): void
    {
        config(['services.admin.emails' => ['admin@sirati.test']]);
        $admin = User::factory()->create(['email' => 'admin@sirati.test']);

        // Explicit null for is_published / sort_order must safely normalize to false / 0.
        $this->actingAs($admin)
            ->postJson(route('admin.job-news.store'), [
                'language' => 'en',
                'title' => 'Normalized Job',
                'body' => 'Job description body',
                'sort_order' => null,
                'is_published' => null,
            ])
            ->assertCreated();

        $this->assertDatabaseHas('job_news', [
            'title' => 'Normalized Job',
            'sort_order' => 0,
            'is_published' => false,
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.education-contents.store'), [
                'language' => 'ar',
                'type' => 'study',
                'title' => 'محتوى تجريبي',
                'body' => 'نص المحتوى',
                'sort_order' => null,
                'is_featured' => null,
                'is_published' => null,
            ])
            ->assertCreated();

        $this->assertDatabaseHas('education_contents', [
            'title' => 'محتوى تجريبي',
            'sort_order' => 0,
            'is_featured' => false,
            'is_published' => false,
        ]);

        // Bulk update rejects > 200 ids.
        $this->actingAs($admin)
            ->postJson(route('admin.job-news.bulk'), [
                'ids' => range(1, 201),
                'action' => 'publish',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ids');
    }

    public function test_register_request_normalizes_mixed_case_email(): void
    {
        Notification::fake();

        $this->postJson('/api/auth/register', [
            'name' => '  Sara Al-Qahtani  ',
            'email' => '  Sara.Qahtani@Example.COM  ',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])
            ->assertCreated()
            ->assertJsonPath('data.user.email', 'sara.qahtani@example.com')
            ->assertJsonPath('data.user.name', 'Sara Al-Qahtani');

        $this->assertDatabaseHas('users', [
            'email' => 'sara.qahtani@example.com',
        ]);
    }
}
