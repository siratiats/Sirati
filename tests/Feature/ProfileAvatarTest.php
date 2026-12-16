<?php

namespace Tests\Feature;

use App\Enums\AiStatus;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Services\CvTemplateRenderer;
use Database\Seeders\CvTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Salem review, issue 5: a profile photo for the profile and the CV. */
class ProfileAvatarTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    public function test_upload_replace_and_remove_keep_one_file_and_the_payload_in_step(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $paths = [];
        foreach (['png', 'jpg', 'webp'] as $extension) {
            $url = $this->post('/api/auth/avatar', [
                'avatar' => UploadedFile::fake()->image("me.$extension", 512, 512),
            ], ['Accept' => 'application/json'])
                ->assertOk()
                ->json('data.avatar_url');

            $path = $user->fresh()->avatar_path;
            $this->assertNotNull($path);
            $this->assertMatchesRegularExpression(
                '/^avatars\/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.(png|jpe?g|webp)$/',
                $path,
                'random file names never reveal the account',
            );
            Storage::disk('public')->assertExists($path);
            $this->assertStringEndsWith('storage/'.$path, $url);
            $paths[] = $path;

            // Only the latest photo is kept.
            $this->assertSame([$path], Storage::disk('public')->files('avatars'));
        }
        $this->assertSame($paths, array_unique($paths));

        $this->getJson('/api/auth/me')->assertJsonPath('data.avatar_url', fn ($url) => str_ends_with($url, end($paths)));

        $this->deleteJson('/api/auth/avatar')->assertOk()->assertJsonPath('data.avatar_url', null);
        $this->assertNull($user->fresh()->avatar_path);
        $this->assertSame([], Storage::disk('public')->files('avatars'));
        // Removing twice is harmless.
        $this->deleteJson('/api/auth/avatar')->assertOk();
    }

    public function test_only_reasonable_images_are_accepted(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        foreach ([
            'not an image' => UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf'),
            'svg' => UploadedFile::fake()->create('me.svg', 5, 'image/svg+xml'),
            'too small' => UploadedFile::fake()->image('me.png', 40, 40),
            'too large' => UploadedFile::fake()->image('me.jpg', 600, 600)->size(6000),
        ] as $label => $file) {
            $this->post('/api/auth/avatar', ['avatar' => $file], ['Accept' => 'application/json'])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('avatar');
            $this->assertNull($user->fresh()->avatar_path, $label);
        }
        $this->post('/api/auth/avatar', [], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_deleting_the_account_deletes_the_photo(): void
    {
        $user = User::factory()->create(['password' => 'password123']);
        Sanctum::actingAs($user);
        $this->post('/api/auth/avatar', [
            'avatar' => UploadedFile::fake()->image('me.png', 300, 300),
        ], ['Accept' => 'application/json'])->assertOk();
        $this->assertNotEmpty(Storage::disk('public')->files('avatars'));

        $this->deleteJson('/api/auth/account', ['password' => 'password123'])->assertOk();
        $this->assertSame([], Storage::disk('public')->files('avatars'));
    }

    public function test_profile_avatar_is_excluded_from_ats_cv_html_and_pdf(): void
    {
        $this->seed(CvTemplateSeeder::class);
        $user = User::factory()->create();
        $cv = GeneratedCv::create([
            'user_id' => $user->id,
            'full_name' => 'Sara Ahmed',
            'email' => 'sara@example.com',
            'phone' => '+966500000000',
            'target_job_title' => 'Engineer',
            'language' => 'en',
            'skills_input' => 'PHP',
            'experience_input' => "Engineer | Acme | 01/2020 - 02/2022\n- Built APIs.",
            'education_input' => 'BSc | KSU | 09/2015 - 06/2019',
            'generated_markdown' => '',
            'form_payload' => [],
            'ai_status' => AiStatus::Completed,
            'score_total' => 80,
            'grade' => 'B',
        ]);
        $renderer = app(CvTemplateRenderer::class);

        $without = $renderer->renderHtml($cv->fresh(), 'ats-classic-professional', forExport: true);
        $this->assertStringNotContainsString('class="photo"', $without);
        $template = $renderer->resolve('ats-classic-professional', 'en');
        $keyWithout = $renderer->pdfFingerprint($cv->fresh(), $template, 'en');

        Sanctum::actingAs($user);
        $this->post('/api/auth/avatar', [
            'avatar' => UploadedFile::fake()->image('me.png', 256, 256),
        ], ['Accept' => 'application/json'])->assertOk();

        $with = $renderer->renderHtml($cv->fresh(), 'ats-classic-professional', forExport: true);
        $this->assertStringNotContainsString('class="photo"', $with);

        $this->assertSame($keyWithout, $renderer->pdfFingerprint($cv->fresh(), $template, 'en'),
            'profile avatar changes must not invalidate ATS CV PDF fingerprints');
        $pdf = $renderer->renderPdfBlob($cv->fresh(), $template, 'en');
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringNotContainsString('/Subtype /Image', $pdf, 'ATS CV PDF must never embed account profile photos');
    }

    public function test_oversized_avatar_upload_is_downscaled_and_stored_compactly(): void
    {
        if (! extension_loaded('gd') || ! function_exists('imagewebp')) {
            $this->markTestSkipped('GD WebP support is required for avatar compression check.');
        }

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $response = $this->post('/api/auth/avatar', [
            'avatar' => UploadedFile::fake()->image('portrait.png', 1200, 900),
        ], ['Accept' => 'application/json'])->assertOk();

        $path = $user->fresh()->avatar_path;
        $this->assertNotNull($path);
        $this->assertStringEndsWith('.webp', $path);
        $this->assertStringEndsWith('storage/'.$path, (string) $response->json('data.avatar_url'));

        $storedBytes = Storage::disk('public')->get($path);
        $this->assertNotEmpty($storedBytes);
        $info = getimagesizefromstring($storedBytes);
        $this->assertIsArray($info);
        $this->assertLessThanOrEqual(512, $info[0]);
        $this->assertLessThanOrEqual(512, $info[1]);
        $this->assertSame(512, $info[0]);
        $this->assertSame(384, $info[1]);
    }
}
