<?php

namespace Tests\Feature;

use App\Contracts\CvAiProvider;
use App\Jobs\GenerateCvContentJob;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Services\I18n\ServerText;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class P0WebC3GateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $provider = Mockery::mock(CvAiProvider::class);
        $provider->shouldReceive('isConfigured')->andReturnTrue();
        $provider->shouldNotReceive('generateCv');
        $this->app->instance(CvAiProvider::class, $provider);
    }

    protected function tearDown(): void
    {
        $this->app['env'] = 'testing';

        parent::tearDown();
    }

    public function test_free_user_past_daily_limit_receives_402_and_creates_no_cv_or_job(): void
    {
        config([
            'monetization.enabled' => true,
            'monetization.free.daily_cv_generations' => 1,
        ]);

        $user = User::factory()->create();
        $this->seedCvCreation($user);

        $response = $this->actingAs($user)->post('/generate-cv', $this->validPayload());

        $response->assertStatus(402);
        $response->assertViewIs('errors.subscription-required');
        $response->assertSee('dir="rtl"', false);
        $response->assertSee('dir="ltr"', false);
        $response->assertSee(ServerText::t('serverPaywallTitle', [], 'ar'));
        $response->assertSee(ServerText::t('serverPaywallTitle', [], 'en'));

        $this->assertDatabaseCount('generated_cvs', 0);
        $this->assertSame(1, DB::table('cv_creations')->where('user_id', $user->id)->count());
        Queue::assertNothingPushed();
    }

    public function test_free_user_with_idempotency_key_replays_existing_cv_even_at_daily_limit(): void
    {
        config([
            'monetization.enabled' => true,
            'monetization.free.daily_cv_generations' => 1,
        ]);

        $user = User::factory()->create();
        $idempotencyKey = 'web-cv-replay-key-001';

        $first = $this->actingAs($user)
            ->withHeader('Idempotency-Key', $idempotencyKey)
            ->post('/generate-cv', $this->validPayload());

        $first->assertRedirect();
        $this->assertDatabaseCount('generated_cvs', 1);
        $existingId = GeneratedCv::firstOrFail()->id;
        Queue::assertPushed(GenerateCvContentJob::class, 1);

        $replay = $this->actingAs($user)
            ->withHeader('Idempotency-Key', $idempotencyKey)
            ->post('/generate-cv', $this->validPayload());

        $replay->assertRedirect();
        $this->assertStringContainsString('/generated-cvs/'.$existingId, (string) $replay->headers->get('Location'));
        $this->assertDatabaseCount('generated_cvs', 1);
        Queue::assertPushed(GenerateCvContentJob::class, 1);
    }

    public static function invalidProductionMonetizationCases(): iterable
    {
        yield 'production_null' => ['production', null];
        yield 'production_malformed_word' => ['production', 'maybe'];
        yield 'staging_blank' => ['staging', '   '];
    }

    #[DataProvider('invalidProductionMonetizationCases')]
    public function test_web_generate_cv_fails_closed_with_503_outside_local_and_testing(
        string $environment,
        mixed $value,
    ): void {
        $this->app['env'] = $environment;
        $this->withoutMiddleware(ValidateCsrfToken::class);
        config(['monetization.enabled' => $value]);
        Log::spy();

        $user = User::factory()->create();

        // Authenticated request
        $response = $this->actingAs($user)->post('/generate-cv', $this->validPayload());

        $response->assertStatus(503);
        $content = $response->getContent();
        $this->assertStringContainsString('dir="rtl"', $content);
        $this->assertStringContainsString('lang="ar"', $content);
        $this->assertStringContainsString('dir="ltr"', $content);
        $this->assertStringContainsString('lang="en"', $content);
        $this->assertStringContainsString(ServerText::t('serverErrorUnavailable', [], 'ar'), $content);
        $this->assertStringContainsString(ServerText::t('serverErrorUnavailable', [], 'en'), $content);
        $this->assertStringNotContainsString('monetization.enabled', $content);
        $this->assertStringNotContainsString('MONETIZATION_ENABLED', $content);
        $this->assertStringNotContainsString('Stack trace', $content);
        if (is_string($value) && trim($value) !== '') {
            $this->assertStringNotContainsString($value, $content);
        }

        $this->assertDatabaseCount('generated_cvs', 0);
        Queue::assertNothingPushed();

        // Guest request must also fail closed before validation/creation.
        auth()->logout();
        $guestResponse = $this->post('/generate-cv', []);
        $guestResponse->assertStatus(503);
        $this->assertDatabaseCount('generated_cvs', 0);
        Queue::assertNothingPushed();

        Log::shouldHaveReceived('critical')->with(
            'Monetization unavailable: required configuration is missing or invalid.',
            ['configuration' => 'monetization.enabled', 'environment' => $environment],
        )->twice();
    }

    public function test_free_user_within_daily_limit_succeeds_with_redirect(): void
    {
        config([
            'monetization.enabled' => true,
            'monetization.free.daily_cv_generations' => 1,
        ]);

        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/generate-cv', $this->validPayload());

        $response->assertRedirect();
        $this->assertDatabaseCount('generated_cvs', 1);
        $this->assertSame(1, DB::table('cv_creations')->where('user_id', $user->id)->count());
        Queue::assertPushed(GenerateCvContentJob::class, 1);
    }

    public function test_premium_user_past_free_daily_limit_succeeds_with_redirect(): void
    {
        config([
            'monetization.enabled' => true,
            'monetization.free.daily_cv_generations' => 1,
        ]);

        $user = User::factory()->create();
        $user->grantSubscription(now()->addMonth());
        $this->seedCvCreation($user);
        $this->seedCvCreation($user);

        $response = $this->actingAs($user)->post('/generate-cv', $this->validPayload());

        $response->assertRedirect();
        $this->assertDatabaseCount('generated_cvs', 1);
        Queue::assertPushed(GenerateCvContentJob::class, 1);
    }

    #[DataProvider('localesProvider')]
    public function test_503_blade_renders_bilingual_rtl_and_ltr_without_leaking_exception_details(string $locale): void
    {
        $previousLocale = app()->getLocale();
        app()->setLocale($locale);

        try {
            $secretMarker = 'INTERNAL_SECRET_CONFIG_MARKER_XYZ_991';
            $exception = new HttpException(503, "monetization.enabled invalid: {$secretMarker}");

            $html = view('errors.503', ['exception' => $exception])->render();

            $this->assertStringContainsString('dir="rtl"', $html);
            $this->assertStringContainsString('lang="ar"', $html);
            $this->assertStringContainsString('dir="ltr"', $html);
            $this->assertStringContainsString('lang="en"', $html);
            $this->assertStringContainsString(ServerText::t('serverErrorUnavailable', [], 'ar'), $html);
            $this->assertStringContainsString(ServerText::t('serverErrorUnavailable', [], 'en'), $html);
            $this->assertStringNotContainsString($secretMarker, $html);
            $this->assertStringNotContainsString('monetization.enabled', $html);
        } finally {
            app()->setLocale($previousLocale);
        }
    }

    public static function localesProvider(): iterable
    {
        yield 'ar' => ['ar'];
        yield 'en' => ['en'];
    }

    private function seedCvCreation(User $user): void
    {
        DB::table('cv_creations')->insert([
            'user_id' => $user->id,
            'generated_cv_id' => null,
            'created_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validPayload(): array
    {
        return [
            'full_name' => 'Salem Sayer',
            'email' => 'salem@example.com',
            'phone' => '+966591890300',
            'linkedin' => 'https://linkedin.com/in/salem',
            'location' => 'Riyadh, Saudi Arabia',
            'target_job_title' => 'Laravel Backend Developer',
            'language' => 'en',
            'summary_input' => 'Backend developer focused on Laravel APIs and dashboards.',
            'skills_input' => 'Laravel, API, SQL, Git, Agile, Backend',
            'experience_input' => 'Backend Developer at Sirati from 2021 to 2025. Developed Laravel APIs for 25 users, improved reporting speed by 35%, and reduced support tickets by 20%.',
            'education_input' => 'Bachelor of Computer Science, 2020',
            'certifications_input' => 'AWS Certified Cloud Practitioner',
        ];
    }
}
