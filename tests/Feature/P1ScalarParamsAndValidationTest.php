<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AppLanguage;
use App\Models\CvTemplate;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Invariant: a client-controlled parameter of the wrong shape (array instead of
 * text) is ignored (2xx) or rejected (4xx), never an HTTP 500; and text limits
 * match the column they are stored in.
 */
final class P1ScalarParamsAndValidationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.admin.emails' => ['admin@example.com']]);
        $this->withoutMiddleware(ValidateCsrfToken::class);
    }

    private function admin(): User
    {
        return User::factory()->create(['email' => 'admin@example.com', 'email_verified_at' => now()]);
    }

    /** @return array<string, array{string}> */
    public static function wrongShapes(): array
    {
        return [
            'empty list' => ['[]='],
            'list' => ['[]=test'],
            'nested' => ['[a][b]=test'],
            'keyed' => ['[k]=test'],
        ];
    }

    #[DataProvider('wrongShapes')]
    public function test_language_middleware_ignores_array_lang_query(string $shape): void
    {
        $this->getJson('/api/mobile/job-news?lang'.$shape)->assertOk();
    }

    public function test_language_middleware_still_accepts_text_language(): void
    {
        $this->getJson('/api/mobile/job-news', ['X-App-Language' => 'en'])->assertOk();
        $this->getJson('/api/mobile/job-news?lang=en')->assertOk();
    }

    #[DataProvider('wrongShapes')]
    public function test_admin_login_rate_limiter_survives_array_email(string $shape): void
    {
        parse_str('email'.$shape.'&password=secret123', $payload);

        $status = $this->post('/admin/login', $payload)->status();

        $this->assertContains($status, [302, 422]);
    }

    #[DataProvider('wrongShapes')]
    public function test_public_jobs_ignore_array_query_params(string $shape): void
    {
        foreach (['city', 'category', 'q'] as $param) {
            $this->get('/jobs?'.$param.$shape)->assertOk();
        }
    }

    #[DataProvider('wrongShapes')]
    public function test_admin_list_pages_ignore_array_filters(string $shape): void
    {
        AppLanguage::query()->firstOrCreate(
            ['code' => 'en'],
            ['name_native' => 'English', 'name_en' => 'English', 'direction' => 'ltr', 'is_enabled' => true, 'is_default' => true],
        );
        $admin = $this->admin();

        $pages = [
            '/admin/templates' => ['template_q', 'template_status', 'template_direction', 'template_renderer'],
            '/admin/education' => ['education_q', 'education_language', 'education_type', 'education_published', 'education_featured'],
            '/admin/jobs' => ['job_q', 'job_source', 'job_status', 'job_language'],
            '/admin/users' => ['q', 'premium', 'verified'],
            '/admin/labels' => ['lang', 'base', 'q', 'filter', 'screen', 'key', 'shot', 'preview'],
        ];
        foreach ($pages as $path => $params) {
            foreach ($params as $param) {
                $response = $this->actingAs($admin)->get($path.'?'.$param.$shape);
                $this->assertSame(200, $response->status(), "{$path}?{$param}{$shape} returned {$response->status()}");
            }
        }
    }

    public function test_admin_filters_still_apply_for_text_values(): void
    {
        $admin = $this->admin();
        User::factory()->create(['name' => 'Zed Needle', 'email' => 'needle@example.com']);
        User::factory()->create(['name' => 'Other Person', 'email' => 'other@example.com']);

        $this->actingAs($admin)->get('/admin/users?q=needle')
            ->assertOk()->assertSee('needle@example.com')->assertDontSee('other@example.com');
    }

    /** @return array<string, array{string}> */
    public static function arrayFields(): array
    {
        return [
            'email' => ['email'],
            'name' => ['name'],
        ];
    }

    #[DataProvider('arrayFields')]
    public function test_register_rejects_array_fields_with_422(string $field): void
    {
        $payload = [
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            $field => ['value'],
        ];

        $this->postJson('/api/auth/register', $payload)->assertStatus(422)->assertJsonValidationErrors([$field]);
    }

    public function test_update_profile_rejects_array_name_and_job_title_with_422(): void
    {
        Sanctum::actingAs(User::factory()->create(['email_verified_at' => now()]));

        $this->putJson('/api/auth/profile', ['name' => ['Alice']])->assertStatus(422);
        $this->putJson('/api/auth/profile', ['name' => 'Alice', 'job_title_id' => [['x']]])->assertStatus(422);
    }

    #[DataProvider('arrayFields')]
    public function test_landing_lead_rejects_array_fields_with_422(string $field): void
    {
        $field = $field === 'name' ? 'full_name' : $field;

        $this->postJson('/landing-leads', [
            'full_name' => 'Alice',
            'email' => 'alice@example.com',
            'role_interest' => 'both',
            $field => ['value'],
        ])->assertStatus(422)->assertJsonValidationErrors([$field]);
    }

    public function test_cv_template_rejects_array_names_and_slug_with_422(): void
    {
        $admin = $this->admin();

        foreach (['name_en', 'name_ar', 'slug'] as $field) {
            $response = $this->actingAs($admin)->postJson('/admin/cv-templates', array_merge($this->templatePayload(), [$field => ['oops']]));
            $this->assertSame(422, $response->status(), "{$field} array returned {$response->status()}");
        }
    }

    /** @return array<string, array{string}> */
    public static function namesWithoutLatinLetters(): array
    {
        return [
            'cjk' => ['日本語'],
            'punctuation' => ['!!!'],
            'symbols' => ['★ ☆ ✪'],
        ];
    }

    #[DataProvider('namesWithoutLatinLetters')]
    public function test_cv_template_without_derivable_slug_is_a_validation_error_not_a_500(string $name): void
    {
        $admin = $this->admin();

        $response = $this->actingAs($admin)->postJson('/admin/cv-templates', array_merge($this->templatePayload(), [
            'name_en' => $name,
            'name_ar' => $name,
        ]));

        $response->assertStatus(422)->assertJsonValidationErrors(['slug']);
        $this->assertSame(0, CvTemplate::query()->count());
    }

    public function test_cv_template_with_derivable_slug_still_derives_it(): void
    {
        $admin = $this->admin();

        $response = $this->actingAs($admin)->postJson('/admin/cv-templates', array_merge($this->templatePayload(), [
            'name_en' => 'Modern Pro',
        ]));

        $this->assertNotSame(500, $response->status());
        $this->assertNotSame(422, $response->status(), $response->getContent());
        $this->assertTrue(CvTemplate::query()->where('slug', 'modern-pro')->exists());
    }

    public function test_cv_template_with_transliterable_arabic_name_derives_a_slug(): void
    {
        $response = $this->actingAs($this->admin())->postJson('/admin/cv-templates', array_merge($this->templatePayload(), [
            'name_en' => 'قالب',
            'name_ar' => 'قالب',
        ]));

        $response->assertCreated();
        $this->assertNotSame('', (string) CvTemplate::query()->firstOrFail()->slug);
    }

    public function test_cv_template_update_without_slug_keeps_the_saved_slug(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->postJson('/admin/cv-templates', array_merge($this->templatePayload(), ['slug' => 'kept-slug']))->assertCreated();
        $template = CvTemplate::query()->where('slug', 'kept-slug')->firstOrFail();

        $response = $this->actingAs($admin)->patchJson("/admin/cv-templates/{$template->id}", array_merge($this->templatePayload(), [
            'name_en' => '日本語',
            'name_ar' => '日本語',
        ]));

        $this->assertNotSame(500, $response->status(), $response->getContent());
        $this->assertSame('kept-slug', $template->fresh()->slug);
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function premiumActions(): array
    {
        return [
            'grant' => ['grant-premium', ['days' => 30]],
            'revoke' => ['revoke-premium', []],
        ];
    }

    /** @param array<string, mixed> $extra */
    #[DataProvider('premiumActions')]
    public function test_premium_reason_matches_the_255_char_audit_column(string $action, array $extra): void
    {
        $admin = $this->admin();
        $user = User::factory()->create(['email_verified_at' => now()]);
        $url = "/admin/users/{$user->id}/{$action}";

        $tooLong = $this->actingAs($admin)->postJson($url, $extra + ['reason' => str_repeat('a', 256)]);
        $this->assertSame(422, $tooLong->status());
        $tooLong->assertJsonValidationErrors(['reason']);
        $this->assertSame(0, DB::table('subscription_audit_logs')->where('user_id', $user->id)->count());

        $multibyte = $this->actingAs($admin)->postJson($url, $extra + ['reason' => str_repeat('س', 256)]);
        $this->assertSame(422, $multibyte->status());

        $fits = $this->actingAs($admin)->postJson($url, $extra + ['reason' => str_repeat('a', 255)]);
        $this->assertNotSame(422, $fits->status(), $fits->getContent());
        $this->assertNotSame(500, $fits->status(), $fits->getContent());
    }

    /** @return array<string, mixed> */
    private function templatePayload(): array
    {
        return [
            'name_ar' => 'كلاسيك',
            'name_en' => 'Classic',
            'renderer_key' => array_key_first(config('cv_templates.renderers')),
            'language_direction' => 'both',
            'supported_languages' => ['ar', 'en'],
        ];
    }
}
