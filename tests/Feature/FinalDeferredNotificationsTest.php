<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendPlannedNotificationJob;
use App\Jobs\SendPushNotificationJob;
use App\Models\JobNews;
use App\Models\JobTitle;
use App\Models\NotificationCampaign;
use App\Models\NotificationDecision;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Models\UserFcmToken;
use App\Services\FirebaseNotificationService;
use App\Services\Notifications\NotificationCampaignService;
use App\Services\Notifications\NotificationTemplateService;
use App\Services\Notifications\SmartJobAlertService;
use App\Services\Notifications\SmartJobMatchScorer;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Deferred notification invariants: C20, C29, C30, C31, C32, C33, C39.
 */
class FinalDeferredNotificationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'smart_notifications.enabled' => true,
            'smart_notifications.recent_activity_hours' => 3,
            'smart_notifications.minimum_gap_hours' => 24,
            'smart_notifications.delivery_window_minutes' => 120,
            'smart_notifications.default_preferred_time' => '18:00',
            'smart_notifications.default_quiet_hours_start' => '22:00',
            'smart_notifications.default_quiet_hours_end' => '08:00',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeAdmin(): User
    {
        $admin = User::factory()->create([
            'email' => 'admin@siratie.com',
            'email_verified_at' => now(),
        ]);
        config(['services.admin.emails' => ['admin@siratie.com']]);

        return $admin;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function reachableUser(array $attributes = [], ?array $preference = null): User
    {
        $user = User::factory()->create(array_merge(['email_verified_at' => now()], $attributes));

        UserFcmToken::query()->create([
            'user_id' => $user->id,
            'token' => 'fcm-'.Str::random(24),
            'platform' => 'android',
            'is_active' => true,
            'last_seen_at' => now(),
        ]);

        if ($preference !== null) {
            NotificationPreference::query()->create(array_merge([
                'user_id' => $user->id,
                'enabled' => true,
                'language' => 'ar',
                'timezone_offset_minutes' => 180,
                'last_active_at' => Carbon::parse('2026-12-15 10:00:00', 'UTC'),
            ], $preference));
        }

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeJob(array $overrides = []): JobNews
    {
        return JobNews::query()->create(array_merge([
            'language' => 'ar',
            'title' => 'Sample Job '.Str::random(5),
            'company' => 'Acme KSA',
            'city' => 'riyadh',
            'is_remote' => false,
            'body' => 'Job description',
            'category' => 'general',
            'is_published' => true,
            'published_at' => now()->subHours(2),
        ], $overrides));
    }

    private function jobTitle(string $slug, string $category): JobTitle
    {
        return JobTitle::query()->create([
            'slug' => $slug,
            'name_ar' => $slug.' ar',
            'name_en' => $slug.' en',
            'category' => $category,
            'is_active' => true,
        ]);
    }

    /** Pin the match score so the SQL pre-filter / rendering is the only variable under test. */
    private function pinScore(int $percent): void
    {
        $scorer = Mockery::mock(SmartJobMatchScorer::class)->makePartial();
        $scorer->shouldReceive('score')->andReturn(['match_percent' => $percent]);
        $this->app->instance(SmartJobMatchScorer::class, $scorer);
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function overlongCityLengths(): array
    {
        return ['36' => [36], '40' => [40], '41' => [41], '52' => [52], '64' => [64]];
    }

    /**
     * C20: for any unmapped target_city, the stored audience always fits VARCHAR(40) while the
     * full city is retained in target_city.
     */
    #[DataProvider('overlongCityLengths')]
    public function test_c20_audience_label_never_exceeds_column_width(int $length): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        $city = str_repeat('x', $length);
        $this->reachableUser(['city_code' => $city], ['preferred_city' => $city]);

        $this->actingAs($admin)->post('/admin/notifications/send', [
            'audience' => 'all',
            'target_city' => $city,
            'title_ar' => 'عنوان',
            'body_ar' => 'محتوى',
        ])->assertRedirect(route('admin.notifications.index'));

        $campaign = NotificationCampaign::query()->latest('id')->firstOrFail();
        $this->assertLessThanOrEqual(40, mb_strlen((string) $campaign->audience));
        $this->assertStringStartsWith('city:', (string) $campaign->audience);
        $this->assertSame($city, $campaign->target_city);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function explicitActions(): array
    {
        return [
            'promo+analysis' => ['promo', 'screen', 'analysis/15'],
            'info+create-cv' => ['info', 'screen', 'create-cv'],
            'tip+nested' => ['tip', 'screen', 'jobs/123/details'],
        ];
    }

    /**
     * C29: an explicit campaign type and an explicit screen destination survive both the
     * persisted campaign and the delivered action, instead of being replaced by deep-link defaults.
     */
    #[DataProvider('explicitActions')]
    public function test_c29_explicit_type_and_screen_action_are_preserved_end_to_end(string $type, string $actionType, string $actionUrl): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        $this->reachableUser(['city_code' => 'riyadh'], ['preferred_city' => 'riyadh']);

        $this->actingAs($admin)->post('/admin/notifications/send', [
            'audience' => 'all',
            'target_city' => 'riyadh',
            'type' => $type,
            'deep_link_type' => 'jobs',
            'action_type' => $actionType,
            'action_url' => $actionUrl,
            'title_ar' => 'عنوان',
            'body_ar' => 'محتوى',
        ])->assertRedirect(route('admin.notifications.index'));

        $campaign = NotificationCampaign::query()->latest('id')->firstOrFail();
        $this->assertSame($type, $campaign->type);
        $this->assertSame($actionType, $campaign->action_type);
        $this->assertSame($actionUrl, $campaign->action_url);

        $captured = [];
        $firebase = Mockery::mock(FirebaseNotificationService::class);
        $firebase->shouldReceive('createAndSendToUser')
            ->once()
            ->andReturnUsing(function ($u, $title, $body, $t, $aType, $aUrl) use (&$captured) {
                $captured = [$aType, $aUrl];

                return ['successes' => 1, 'failures' => 0, 'notification_id' => null];
            });
        $this->app->instance(FirebaseNotificationService::class, $firebase);

        app(NotificationCampaignService::class)->processCampaign($campaign, Carbon::parse('2026-12-17 10:00:00', 'UTC'));

        $this->assertSame([$actionType, $actionUrl], $captured);
    }

    /**
     * C29 (contrast): without an explicit destination the deep-link default still applies.
     */
    public function test_c29_without_explicit_action_deep_link_default_still_applies(): void
    {
        $this->reachableUser(['city_code' => 'riyadh'], ['preferred_city' => 'riyadh']);
        $campaign = NotificationCampaign::query()->create([
            'title' => 'Jobs',
            'body' => 'Body',
            'target_city' => 'riyadh',
            'deep_link_type' => 'jobs',
            'action_type' => 'screen',
            'action_url' => '   ',
            'status' => NotificationCampaign::STATUS_QUEUED,
        ]);

        $captured = [];
        $firebase = Mockery::mock(FirebaseNotificationService::class);
        $firebase->shouldReceive('createAndSendToUser')
            ->once()
            ->andReturnUsing(function ($u, $title, $body, $t, $aType, $aUrl) use (&$captured) {
                $captured = [$aType, $aUrl];

                return ['successes' => 1, 'failures' => 0, 'notification_id' => null];
            });
        $this->app->instance(FirebaseNotificationService::class, $firebase);

        app(NotificationCampaignService::class)->processCampaign($campaign, Carbon::parse('2026-12-17 10:00:00', 'UTC'));

        $this->assertSame(['screen', 'jobs?city=riyadh'], $captured);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function riyadhSpellings(): array
    {
        return [
            'arabic' => ['الرياض'],
            'english' => ['Riyadh'],
            'slug' => ['riyadh'],
            'padded' => ['  RIYADH  '],
        ];
    }

    /**
     * C30: any spelling of a city resolves to the same audience as its canonical slug.
     */
    #[DataProvider('riyadhSpellings')]
    public function test_c30_audience_query_matches_any_spelling_of_the_city(string $spelling): void
    {
        $viaPreference = $this->reachableUser([], ['preferred_city' => 'riyadh']);
        $viaProfile = $this->reachableUser(['city_code' => 'riyadh'], ['preferred_city' => null]);
        $other = $this->reachableUser(['city_code' => 'jeddah'], ['preferred_city' => 'jeddah']);

        $service = app(NotificationCampaignService::class);
        $ids = $service->audienceQuery(targetCity: $spelling)->pluck('id')->sort()->values()->all();

        $this->assertSame([$viaPreference->id, $viaProfile->id], $ids);
        $this->assertNotContains($other->id, $ids);
        $this->assertSame(2, $service->estimateAudienceCount(targetCity: $spelling));
    }

    /**
     * C31: a job with a title id but only a 'general' category must not drop users the scorer
     * would accept; a specific category still narrows the audience.
     */
    public function test_c31_general_category_does_not_prefilter_by_job_title(): void
    {
        Bus::fake([SendPushNotificationJob::class]);
        $this->pinScore(100);
        $now = Carbon::parse('2026-12-17 12:00:00', 'UTC');

        $jobTitleA = $this->jobTitle('title-a', 'software');
        $jobTitleB = $this->jobTitle('title-b', 'finance');
        $user = $this->reachableUser(['job_title_id' => $jobTitleB->id], [
            'language' => 'en',
            'last_active_at' => $now->copy()->subDay(),
        ]);

        $general = $this->makeJob(['job_title_id' => $jobTitleA->id, 'category' => 'general', 'published_at' => $now]);
        $res = app(SmartJobAlertService::class)->notifyForJob($general, $now);

        $this->assertSame(1, $res['sent'], 'general-category job must reach a 100% matching user on a different title');
        Bus::assertDispatched(SendPushNotificationJob::class, fn ($j) => $j->userId === $user->id);
    }

    public function test_c31_specific_category_still_narrows_to_relevant_users(): void
    {
        Bus::fake([SendPushNotificationJob::class]);
        $this->pinScore(100);
        $now = Carbon::parse('2026-12-17 12:00:00', 'UTC');

        $jobTitleA = $this->jobTitle('title-a', 'software');
        $jobTitleB = $this->jobTitle('title-b', 'finance');
        $this->reachableUser(['job_title_id' => $jobTitleB->id], [
            'language' => 'en',
            'last_active_at' => $now->copy()->subDay(),
        ]);

        $specific = $this->makeJob(['job_title_id' => $jobTitleA->id, 'category' => 'software', 'published_at' => $now]);
        $res = app(SmartJobAlertService::class)->notifyForJob($specific, $now);

        $this->assertSame(0, $res['sent']);
        Bus::assertNotDispatched(SendPushNotificationJob::class);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function cityRenderings(): array
    {
        return [
            'ar hafar' => ['hafar_albatin', 'ar', 'حفر الباطن', 'hafar_albatin'],
            'en hafar' => ['hafar_albatin', 'en', 'Hafar Albatin', 'hafar_albatin'],
            'ar ras tanura' => ['ras_tanura', 'ar', 'رأس تنورة', 'ras_tanura'],
            'en khamis' => ['khamis_mushait', 'en', 'Khamis Mushait', 'khamis_mushait'],
        ];
    }

    /**
     * C32: a stored city slug is never rendered raw; it becomes a localized label.
     */
    #[DataProvider('cityRenderings')]
    public function test_c32_smart_alert_renders_localized_city_label_not_slug(string $slug, string $language, string $expectedLabel, string $rawSlug): void
    {
        Bus::fake([SendPushNotificationJob::class]);
        $this->pinScore(100);
        $now = Carbon::parse('2026-12-17 12:00:00', 'UTC');

        $this->reachableUser(['job_title_other' => 'Engineer'], [
            'language' => $language,
            'last_active_at' => $now->copy()->subDay(),
        ]);

        $job = $this->makeJob(['category' => 'software', 'city' => $slug, 'published_at' => $now]);
        $res = app(SmartJobAlertService::class)->notifyForJob($job, $now);

        $this->assertSame(1, $res['sent']);
        Bus::assertDispatched(SendPushNotificationJob::class, function (SendPushNotificationJob $pushed) use ($expectedLabel, $rawSlug) {
            return str_contains($pushed->body, $expectedLabel) && ! str_contains($pushed->body, $rawSlug);
        });
    }

    /**
     * C33: a planned notification whose context has no language renders entirely in the
     * resolved default language - no Arabic city/role placeholders inside an English template.
     */
    public function test_c33_planned_digest_without_context_language_renders_in_default_language(): void
    {
        config(['smart_notifications.default_language' => 'en']);
        $user = $this->reachableUser([], ['language' => 'en']);

        $captured = null;
        $firebase = Mockery::mock(FirebaseNotificationService::class)->makePartial();
        $firebase->shouldReceive('sendToTokens')->andReturnUsing(function ($tokens, $title, $body, $data) use (&$captured) {
            $captured = compact('title', 'body');

            return ['total' => 1, 'successes' => 1, 'failures' => 0, 'invalid_tokens' => []];
        });
        $this->app->instance(FirebaseNotificationService::class, $firebase);

        foreach (['city', 'national'] as $i => $scope) {
            $captured = null;
            $decision = NotificationDecision::query()->create([
                'user_id' => $user->id,
                'source' => NotificationDecision::SOURCE_PLANNER,
                'rule_key' => 'city_daily_digest',
                'template_key' => 'city_daily_digest',
                'context' => [
                    'type' => 'jobs',
                    'action_type' => 'screen',
                    'action_url' => 'jobs?city=riyadh',
                    'scope' => $scope,
                    'city' => 'riyadh',
                    'city_name_ar' => 'الرياض',
                    'city_name_en' => 'Riyadh',
                    'role_ar' => 'مهندس برمجيات',
                    'role_en' => 'Software Engineer',
                    'count' => 7,
                ],
                'idempotency_key' => 'c33:'.$user->id.':'.$i,
                'scheduled_for' => now(),
                'status' => 'queued',
                'queued_at' => now(),
            ]);

            (new SendPlannedNotificationJob($decision->id))->handle($firebase, app(NotificationTemplateService::class));

            $this->assertNotNull($captured, "scope {$scope} was not delivered");
            $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', $captured['title'].' '.$captured['body'], "scope {$scope} leaked Arabic");
        }
    }

    /**
     * C39: re-enabling notifications reactivates only the newest token per device; a superseded
     * rotated token never comes back, while other devices keep their own newest token.
     */
    public function test_c39_reenable_reactivates_only_newest_token_per_device(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        NotificationPreference::query()->create([
            'user_id' => $user->id,
            'enabled' => false,
            'language' => 'ar',
            'timezone_offset_minutes' => 180,
            'last_active_at' => now(),
        ]);

        $make = fn (string $token, ?string $device, Carbon $seen) => UserFcmToken::query()->create([
            'user_id' => $user->id,
            'token' => $token,
            'device_id' => $device,
            'platform' => 'android',
            'is_active' => false,
            'last_seen_at' => $seen,
        ]);

        $t1 = $make('T1', 'dev-1', now()->subDays(3));
        $t2 = $make('T2', 'dev-1', now()->subDay());
        $t3 = $make('T3', 'dev-2', now()->subDays(5));
        // Same last_seen_at: the higher id wins.
        $t4 = $make('T4', 'dev-3', Carbon::parse('2026-01-01 00:00:00'));
        $t5 = $make('T5', 'dev-3', Carbon::parse('2026-01-01 00:00:00'));
        // Tokens without a device_id cannot be grouped: each is treated as its own device.
        $noDeviceA = $make('T7', null, now()->subDays(2));
        $noDeviceB = $make('T8', null, now()->subDay());
        // Never seen: must stay inactive.
        $never = UserFcmToken::query()->create([
            'user_id' => $user->id, 'token' => 'T6', 'device_id' => 'dev-4',
            'platform' => 'android', 'is_active' => false, 'last_seen_at' => null,
        ]);

        Sanctum::actingAs($user);
        $this->putJson('/api/mobile/notification-preferences', ['enabled' => true])->assertOk();

        $active = fn (UserFcmToken $t): bool => (bool) $t->fresh()->is_active;
        $this->assertFalse($active($t1), 'superseded rotated token must not be reactivated');
        $this->assertTrue($active($t2));
        $this->assertTrue($active($t3));
        $this->assertFalse($active($t4));
        $this->assertTrue($active($t5));
        $this->assertFalse($active($never));
        $this->assertTrue($active($noDeviceA));
        $this->assertTrue($active($noDeviceB));
    }

    /**
     * C39: disabling then re-enabling is stable - exactly one active token per device remains.
     */
    public function test_c39_disable_enable_cycle_keeps_one_active_token_per_device(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        foreach ([['T1', now()->subDays(2)], ['T2', now()->subDay()]] as [$token, $seen]) {
            UserFcmToken::query()->create([
                'user_id' => $user->id, 'token' => $token, 'device_id' => 'dev-1',
                'platform' => 'android', 'is_active' => $token === 'T2', 'last_seen_at' => $seen,
            ]);
        }

        Sanctum::actingAs($user);
        $this->putJson('/api/mobile/notification-preferences', ['enabled' => false])->assertOk();
        $this->assertSame(0, UserFcmToken::query()->where('user_id', $user->id)->where('is_active', true)->count());

        $this->putJson('/api/mobile/notification-preferences', ['enabled' => true])->assertOk();
        $this->assertSame(['T2'], UserFcmToken::query()->where('user_id', $user->id)->where('is_active', true)->pluck('token')->all());
    }
}
