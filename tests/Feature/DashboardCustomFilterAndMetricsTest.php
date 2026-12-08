<?php

namespace Tests\Feature;

use App\Models\AppInstall;
use App\Models\SiteVisit;
use App\Models\SubscriptionWebhookEvent;
use App\Models\User;
use App\Services\Admin\DashboardMetrics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DashboardCustomFilterAndMetricsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_EMAIL = 'admin@sirati.test';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.admin.emails' => [self::ADMIN_EMAIL]]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_app_installs_endpoint_records_ios_and_android_once_per_install_id(): void
    {
        $iosId = '11111111-1111-4111-8111-111111111111';
        $androidId = '22222222-2222-4222-8222-222222222222';

        $this->postJson('/api/mobile/app-installs', [
            'install_id' => $iosId,
            'platform' => 'ios',
            'app_version' => '1.2.0',
        ])->assertCreated()->assertJson(['recorded' => true, 'already_recorded' => false]);

        // Repeated report for the same install_id must be idempotent.
        $this->postJson('/api/mobile/app-installs', [
            'install_id' => $iosId,
            'platform' => 'ios',
            'app_version' => '1.2.0',
        ])->assertOk()->assertJson(['recorded' => true, 'already_recorded' => true]);

        $this->postJson('/api/mobile/app-installs', [
            'install_id' => $androidId,
            'platform' => 'android',
        ])->assertCreated();

        $this->postJson('/api/mobile/app-installs', [
            'install_id' => '33333333-3333-4333-8333-333333333333',
            'platform' => 'windows',
        ])->assertUnprocessable();

        $this->assertSame(2, AppInstall::count());
        $this->assertSame(1, AppInstall::where('platform', 'ios')->count());
        $this->assertSame(1, AppInstall::where('platform', 'android')->count());
    }

    public function test_site_visits_records_real_browsers_and_ignores_bots_and_admin_paths(): void
    {
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15'])
            ->postJson('/api/site-visits', ['path' => '/', 'locale' => 'ar', 'referrer' => 'https://google.com/search?q=sirati'])
            ->assertNoContent();

        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36'])
            ->postJson('/api/site-visits', ['path' => '/en/', 'locale' => 'en'])
            ->assertNoContent();

        // Bots and admin paths must never be counted.
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'])
            ->postJson('/api/site-visits', ['path' => '/'])
            ->assertNoContent();

        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)'])
            ->postJson('/api/site-visits', ['path' => '/admin'])
            ->assertNoContent();

        $this->assertSame(2, SiteVisit::count());
        $this->assertDatabaseHas('site_visits', ['path' => '/', 'locale' => 'ar', 'device_type' => 'ios', 'referrer_host' => 'google.com']);
        $this->assertDatabaseHas('site_visits', ['path' => '/en/', 'locale' => 'en', 'device_type' => 'android']);
    }

    public function test_custom_date_filter_and_growth_metrics_respect_selected_window(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');
        $admin = User::factory()->create(['email' => self::ADMIN_EMAIL, 'created_at' => Carbon::parse('2026-10-01 10:00:00')]);

        // Users inside custom window (Nov 1 - Nov 10)
        $paidUser = User::factory()->create([
            'created_at' => Carbon::parse('2026-11-05 10:00:00'),
            'is_premium' => true,
            'premium_until' => Carbon::parse('2026-12-30 00:00:00'),
            'subscription_provider' => User::STORE_PROVIDER,
        ]);
        $adminGranted = User::factory()->create([
            'created_at' => Carbon::parse('2026-11-06 10:00:00'),
            'is_premium' => true,
            'premium_until' => Carbon::parse('2026-12-30 00:00:00'),
            'subscription_provider' => User::ADMIN_PROVIDER,
        ]);
        User::factory()->create(['created_at' => Carbon::parse('2026-11-18 10:00:00')]); // outside custom window

        SubscriptionWebhookEvent::forceCreate([
            'event_id' => 'evt-in-window',
            'event_type' => 'INITIAL_PURCHASE',
            'app_user_id' => (string) $paidUser->id,
            'payload' => ['type' => 'INITIAL_PURCHASE'],
            'processed_at' => Carbon::parse('2026-11-05 11:00:00'),
            'created_at' => Carbon::parse('2026-11-05 11:00:00'),
        ]);
        SubscriptionWebhookEvent::forceCreate([
            'event_id' => 'evt-outside-window',
            'event_type' => 'INITIAL_PURCHASE',
            'app_user_id' => (string) $adminGranted->id,
            'payload' => ['type' => 'INITIAL_PURCHASE'],
            'processed_at' => Carbon::parse('2026-11-18 11:00:00'),
            'created_at' => Carbon::parse('2026-11-18 11:00:00'),
        ]);

        // App installs: 2 iOS + 1 Android inside window, 1 Android outside window
        AppInstall::forceCreate(['install_id' => 'ios-in-1', 'platform' => 'ios', 'created_at' => Carbon::parse('2026-11-02 09:00:00')]);
        AppInstall::forceCreate(['install_id' => 'ios-in-2', 'platform' => 'ios', 'created_at' => Carbon::parse('2026-11-08 09:00:00')]);
        AppInstall::forceCreate(['install_id' => 'and-in-1', 'platform' => 'android', 'created_at' => Carbon::parse('2026-11-09 09:00:00')]);
        AppInstall::forceCreate(['install_id' => 'and-out-1', 'platform' => 'android', 'created_at' => Carbon::parse('2026-11-19 09:00:00')]);

        // Site visits: 3 inside window (2 unique hashes), 1 outside window
        SiteVisit::create(['path' => '/', 'locale' => 'ar', 'device_type' => 'ios', 'visitor_hash' => str_repeat('a', 64), 'created_at' => Carbon::parse('2026-11-03 10:00:00')]);
        SiteVisit::create(['path' => '/en/', 'locale' => 'en', 'device_type' => 'ios', 'visitor_hash' => str_repeat('a', 64), 'created_at' => Carbon::parse('2026-11-03 12:00:00')]);
        SiteVisit::create(['path' => '/', 'locale' => 'ar', 'device_type' => 'android', 'visitor_hash' => str_repeat('b', 64), 'created_at' => Carbon::parse('2026-11-07 10:00:00')]);
        SiteVisit::create(['path' => '/', 'locale' => 'ar', 'device_type' => 'desktop', 'visitor_hash' => str_repeat('c', 64), 'created_at' => Carbon::parse('2026-11-19 10:00:00')]);

        $metrics = app(DashboardMetrics::class)->compute('custom', now(), '2026-11-01', '2026-11-10');

        $this->assertSame('custom', $metrics['window']['range']);
        $this->assertSame('day', $metrics['window']['unit']);
        $this->assertSame('2026-11-01', $metrics['window']['from']);
        $this->assertSame('2026-11-10', $metrics['window']['to']);

        $this->assertSame(3, $metrics['app_downloads']['total']);
        $this->assertSame(2, $metrics['app_downloads']['ios']);
        $this->assertSame(1, $metrics['app_downloads']['android']);
        $this->assertSame(4, $metrics['app_downloads']['all_time_total']);

        $this->assertSame(3, $metrics['site_visits']['total']);
        $this->assertSame(2, $metrics['site_visits']['unique']);

        // Paid vs Users: 3 users existed by Nov 10 (admin + paidUser + adminGranted); 1 is store-paid, 1 is admin-granted
        $this->assertSame(3, $metrics['paid_vs_users']['total_users']);
        $this->assertSame(1, $metrics['paid_vs_users']['paid_users']);
        $this->assertSame(1, $metrics['paid_vs_users']['admin_granted_users']);
        $this->assertSame(1, $metrics['paid_vs_users']['payments_in_range']);
        $this->assertSame(2, $metrics['paid_vs_users']['new_users_in_range']);
        $this->assertEqualsWithDelta(33.33, $metrics['paid_vs_users']['conversion_rate'], 0.01);

        // Verify the admin dashboard renders custom range + new KPI sections
        $this->actingAs($admin)
            ->get(route('admin.index', ['range' => 'custom', 'from' => '2026-11-01', 'to' => '2026-11-10']))
            ->assertOk()
            ->assertSee('App downloads')
            ->assertSee('iOS: 2')
            ->assertSee('Android: 1')
            ->assertSee('Website visits')
            ->assertSee('Paid vs users')
            ->assertSee('Education waitlist');
    }

    public function test_custom_window_handles_swapped_dates_single_day_and_long_ranges(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');
        $service = app(DashboardMetrics::class);

        // Swapped dates auto-correct
        $swapped = $service->window('custom', now(), '2026-11-15', '2026-11-05');
        $this->assertSame('2026-11-05', $swapped['from']);
        $this->assertSame('2026-11-15', $swapped['to']);
        $this->assertSame('day', $swapped['unit']);

        // Single day uses hourly buckets
        $single = $service->window('custom', now(), '2026-11-10', '2026-11-10');
        $this->assertSame('hour', $single['unit']);
        $this->assertCount(24, $single['buckets']);

        // > 90 days uses monthly buckets
        $long = $service->window('custom', now(), '2026-06-01', '2026-11-15');
        $this->assertSame('month', $long['unit']);
        $this->assertCount(6, $long['buckets']);

        // Future dates clamp cleanly so start <= end and buckets are never empty
        $future = $service->window('custom', now(), '2026-11-22', '2026-11-28');
        $this->assertTrue($future['start']->lte($future['end']));
        $this->assertNotEmpty($future['buckets']);
        $this->assertSame('2026-11-20', $future['from']);
        $this->assertSame('2026-11-20', $future['to']);
    }

    public function test_historical_paid_vs_users_never_exceeds_total_users(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');

        // Only 1 free user existed in October
        User::factory()->create(['created_at' => Carbon::parse('2026-10-05 10:00:00')]);

        // 3 paid users signed up LATER in November
        for ($i = 0; $i < 3; $i++) {
            User::factory()->create([
                'created_at' => Carbon::parse('2026-11-15 10:00:00'),
                'is_premium' => true,
                'premium_until' => Carbon::parse('2026-12-30 00:00:00'),
                'subscription_provider' => User::STORE_PROVIDER,
            ]);
        }

        $metrics = app(DashboardMetrics::class)->compute('custom', now(), '2026-10-01', '2026-10-15');
        $paid = $metrics['paid_vs_users'];

        $this->assertSame(1, $paid['total_users']);
        $this->assertSame(0, $paid['paid_users']);
        $this->assertLessThanOrEqual($paid['total_users'], $paid['paid_users']);
        $this->assertLessThanOrEqual(100.0, $paid['conversion_rate']);
    }

    public function test_trial_and_sandbox_webhook_events_are_excluded_from_payments_in_range(): void
    {
        Carbon::setTestNow('2026-11-20 12:00:00');
        $u1 = User::factory()->create();
        $u2 = User::factory()->create();

        SubscriptionWebhookEvent::forceCreate([
            'event_id' => 'evt-trial',
            'event_type' => 'INITIAL_PURCHASE',
            'app_user_id' => (string) $u1->id,
            'payload' => ['event' => ['type' => 'INITIAL_PURCHASE', 'period_type' => 'TRIAL', 'environment' => 'PRODUCTION']],
            'processed_at' => now()->subHour(),
            'created_at' => now()->subHour(),
        ]);
        SubscriptionWebhookEvent::forceCreate([
            'event_id' => 'evt-sandbox',
            'event_type' => 'INITIAL_PURCHASE',
            'app_user_id' => (string) $u1->id,
            'payload' => ['event' => ['type' => 'INITIAL_PURCHASE', 'period_type' => 'NORMAL', 'environment' => 'SANDBOX']],
            'processed_at' => now()->subHour(),
            'created_at' => now()->subHour(),
        ]);
        SubscriptionWebhookEvent::forceCreate([
            'event_id' => 'evt-real-paid',
            'event_type' => 'INITIAL_PURCHASE',
            'app_user_id' => (string) $u2->id,
            'payload' => ['event' => ['type' => 'INITIAL_PURCHASE', 'period_type' => 'NORMAL', 'environment' => 'PRODUCTION']],
            'processed_at' => now()->subHour(),
            'created_at' => now()->subHour(),
        ]);

        $metrics = app(DashboardMetrics::class)->compute('today', now());
        $this->assertSame(1, $metrics['paid_vs_users']['payments_in_range']);
        $this->assertSame(1, $metrics['paid_vs_users']['paying_users_in_range']);
    }
}
