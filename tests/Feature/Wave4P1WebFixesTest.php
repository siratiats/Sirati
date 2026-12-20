<?php

namespace Tests\Feature;

use App\Enums\AiStatus;
use App\Models\AppLanguage;
use App\Models\AppTranslationKey;
use App\Models\CvAnalysis;
use App\Models\GeneratedCv;
use App\Models\SubscriptionAuditLog;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\PremiumTestAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use RuntimeException;
use Tests\TestCase;

class Wave4P1WebFixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_signed_record_access_allows_verified_explicit_admin_and_blocks_others(): void
    {
        $owner = User::factory()->create(['email' => 'owner@sirati.test']);
        $admin = User::factory()->create(['email' => 'Ops.Admin@Sirati.Test']);
        $unverifiedAdmin = User::factory()->unverified()->create(['email' => 'unverified.admin@sirati.test']);
        $nonAdmin = User::factory()->create(['email' => 'other@sirati.test']);

        $analysis = CvAnalysis::create([
            'user_id' => $owner->id,
            'target_job_title' => 'Backend Engineer',
            'input_method' => 'paste',
            'resume_text' => 'Experienced PHP and Laravel backend developer building APIs.',
            'score_total' => 80,
            'grade' => 'A',
            'job_match' => 75,
            'criteria' => [],
            'strengths' => [],
            'weaknesses' => [],
            'keywords_found' => [],
            'keywords_missing' => [],
            'quick_wins' => [],
            'ai_status' => AiStatus::NotConfigured,
        ]);

        $cv = GeneratedCv::create([
            'user_id' => $owner->id,
            'full_name' => 'Owner Candidate',
            'email' => 'owner@sirati.test',
            'phone' => '+966500000001',
            'linkedin' => 'https://linkedin.com/in/owner',
            'location' => 'Riyadh',
            'target_job_title' => 'Backend Engineer',
            'language' => 'en',
            'summary_input' => 'Backend engineer building Laravel APIs.',
            'skills_input' => 'PHP, Laravel, SQL',
            'experience_input' => 'Developed backend APIs and improved throughput by 40% over three years.',
            'education_input' => 'BSc Computer Science',
            'generated_markdown' => "# Owner Candidate\n\n## Skills\nPHP, Laravel, SQL",
            'form_payload' => [],
            'ai_status' => AiStatus::Completed,
            'score_total' => 82,
            'grade' => 'A',
            'criteria' => [],
        ]);

        // Empty ADMIN_EMAILS must fail closed (403) even in testing for non-owners.
        config(['services.admin.emails' => []]);
        $this->actingAs($nonAdmin)->get(route('analyses.show', $analysis))->assertForbidden();
        $this->actingAs($nonAdmin)->get(route('generated-cvs.show', $cv))->assertForbidden();
        $this->actingAs($nonAdmin)->get(route('generated-cvs.pdf', $cv))->assertForbidden();

        // Explicit admin allow-list grants verified admins (case-insensitive) and denies others.
        config(['services.admin.emails' => ['ops.admin@sirati.test', 'unverified.admin@sirati.test']]);

        $this->actingAs($admin)->get(route('analyses.show', $analysis))->assertOk();
        $this->actingAs($admin)->get(route('generated-cvs.show', $cv))->assertOk();
        $pdfResponse = $this->actingAs($admin)->get(route('generated-cvs.pdf', $cv));
        $pdfResponse->assertOk();
        $this->assertSame('application/pdf', $pdfResponse->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF', (string) $pdfResponse->getContent());

        // Unverified account matching admin email must still be denied.
        $this->actingAs($unverifiedAdmin)->get(route('analyses.show', $analysis))->assertForbidden();
        $this->actingAs($unverifiedAdmin)->get(route('generated-cvs.show', $cv))->assertForbidden();
        $this->actingAs($unverifiedAdmin)->get(route('generated-cvs.pdf', $cv))->assertForbidden();

        // Non-admin user must still be denied.
        $this->actingAs($nonAdmin)->get(route('analyses.show', $analysis))->assertForbidden();
        $this->actingAs($nonAdmin)->get(route('generated-cvs.show', $cv))->assertForbidden();
        $this->actingAs($nonAdmin)->get(route('generated-cvs.pdf', $cv))->assertForbidden();

        // Owner retains direct access without signature.
        $this->actingAs($owner)->get(route('analyses.show', $analysis))->assertOk();
        $this->actingAs($owner)->get(route('generated-cvs.show', $cv))->assertOk();
    }

    public function test_admin_languages_and_labels_handle_array_query_parameters_without_500(): void
    {
        $admin = User::factory()->create(['email' => 'admin@sirati.test']);
        config(['services.admin.emails' => ['admin@sirati.test']]);

        AppLanguage::updateOrCreate(
            ['code' => 'ar'],
            [
                'name' => 'Arabic',
                'native_name' => 'العربية',
                'direction' => 'rtl',
                'is_enabled' => true,
                'is_default' => true,
                'sort_order' => 0,
                'version' => 1,
            ],
        );
        AppLanguage::updateOrCreate(
            ['code' => 'en'],
            [
                'name' => 'English',
                'native_name' => 'English',
                'direction' => 'ltr',
                'fallback_code' => 'ar',
                'is_enabled' => true,
                'is_default' => false,
                'sort_order' => 1,
                'version' => 1,
            ],
        );
        AppTranslationKey::firstOrCreate(
            ['key' => 'appTitle'],
            [
                'group' => 'app',
                'description' => 'App title',
                'placeholders' => [],
                'is_icu' => false,
            ],
        );

        $this->actingAs($admin)
            ->get('/admin/languages?history[]=ar&history[extra]=en')
            ->assertOk();

        $this->actingAs($admin)
            ->get('/admin/labels?base[]=en&page[]=2')
            ->assertOk()
            ->assertDontSee('base%5B', false)
            ->assertDontSee('page%5B', false);

        // Verify labels view encodes phone live JSON with invalid-UTF8 substitution flag.
        $labelsBlade = (string) file_get_contents(resource_path('views/admin/labels.blade.php'));
        $this->assertStringContainsString('JSON_INVALID_UTF8_SUBSTITUTE', $labelsBlade);
        $this->assertStringContainsString('JSON_THROW_ON_ERROR', $labelsBlade);
    }

    public function test_admin_notifications_requires_confirmation_only_for_broadcast_send(): void
    {
        $admin = User::factory()->create(['email' => 'admin@sirati.test']);
        config(['services.admin.emails' => ['admin@sirati.test']]);

        $html = $this->actingAs($admin)
            ->get(route('admin.notifications.index'))
            ->assertOk()
            ->getContent();

        $dom = new \DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();

        $xpath = new \DOMXPath($dom);
        $sendButtons = $xpath->query('//form[@id="notification-compose-form"]//button[@type="submit" and @name="mode" and @value="send"]');
        $testButtons = $xpath->query('//form[@id="notification-compose-form"]//button[@type="submit" and @name="mode" and @value="test"]');

        $this->assertSame(1, $sendButtons->length);
        $this->assertNotEmpty(trim($sendButtons->item(0)->getAttribute('data-confirm')));

        $this->assertSame(1, $testButtons->length);
        $this->assertSame('', $testButtons->item(0)->getAttribute('data-confirm'));
    }

    public function test_database_seeder_is_idempotent_and_skips_test_user_in_production(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(1, User::query()->where('email', 'test@example.com')->count());

        User::query()->where('email', 'test@example.com')->delete();

        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            $this->artisan('db:seed', ['--force' => true])->assertSuccessful();
            $this->assertSame(0, User::query()->where('email', 'test@example.com')->count());
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }

    public function test_premium_test_account_seeder_fails_closed_outside_dev_and_uses_config(): void
    {
        $seeder = app(PremiumTestAccountSeeder::class);
        $originalEnv = $this->app['env'];

        foreach (['production', 'staging'] as $env) {
            $this->app['env'] = $env;
            Config::set('seeding.premium_test_email', 'tester@example.com');
            try {
                $seeder->run();
                $this->fail("Expected PremiumTestAccountSeeder to refuse environment '{$env}'.");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('local/testing', $e->getMessage());
            } finally {
                $this->app['env'] = $originalEnv;
            }
        }

        // Missing/invalid config email must throw rather than falling back to a hardcoded personal email.
        foreach ([null, '', '   ', 'not-an-email'] as $badEmail) {
            Config::set('seeding.premium_test_email', $badEmail);
            try {
                $seeder->run();
                $this->fail('Expected PremiumTestAccountSeeder to reject invalid/missing email.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('SEED_PREMIUM_EMAIL', $e->getMessage());
            }
        }

        $source = (string) file_get_contents(database_path('seeders/PremiumTestAccountSeeder.php'));
        $this->assertStringNotContainsString('@gmail.com', strtolower($source));

        // Valid config in testing grants premium and records an audit log entry.
        Config::set('seeding.premium_test_email', 'qa-tester@example.com');
        Config::set('seeding.premium_test_months', 3);
        $seeder->run();

        $user = User::query()->where('email', 'qa-tester@example.com')->firstOrFail();
        $this->assertTrue($user->isPremium());
        $this->assertTrue($user->premium_until->between(now()->addMonths(3)->subMinute(), now()->addMonths(3)->addMinute()));
        $this->assertDatabaseHas(SubscriptionAuditLog::class, [
            'user_id' => $user->id,
            'action' => 'seeder_grant',
        ]);
    }
}
