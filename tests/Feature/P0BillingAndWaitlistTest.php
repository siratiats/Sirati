<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\EducationWaitlistController;
use App\Models\EducationWaitlistEntry;
use App\Models\SubscriptionAuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class P0BillingAndWaitlistTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        Carbon::setTestNow(Carbon::now()->startOfSecond());
        config([
            'services.revenuecat.webhook_secret' => 'whsec_p0_test',
            'services.revenuecat.entitlement_id' => 'pro',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function webhook(array $event)
    {
        $event['id'] ??= 'evt_p0_'.Str::random(12);
        $event['entitlement_ids'] ??= ['pro'];

        return $this->postJson(
            '/api/webhooks/revenuecat',
            ['event' => $event],
            ['Authorization' => 'Bearer whsec_p0_test'],
        );
    }

    // --------------------------------------------------------------- C4 tests

    public static function victimEmailVariants(): iterable
    {
        return [
            'exact_lower' => ['victim@example.com'],
            'mixed_case' => ['Victim@Example.COM'],
        ];
    }

    #[DataProvider('victimEmailVariants')]
    public function test_c4_unverified_attacker_cannot_read_hijack_or_cascade_delete_waitlist_entry(string $attackerEmail): void
    {
        $victimEntry = EducationWaitlistEntry::create([
            'user_id' => null,
            'name' => 'Victim User',
            'email' => 'victim@example.com',
            'platform' => 'ios',
        ]);

        $attacker = User::factory()->unverified()->create([
            'email' => $attackerEmail,
            'password' => Hash::make('secret1234'),
        ]);

        Sanctum::actingAs($attacker);

        $this->getJson('/api/mobile/education-interest/status')
            ->assertForbidden()
            ->assertJsonMissing(['registered' => true])
            ->assertJsonMissingPath('registered_at');

        $this->postJson('/api/mobile/education-interest', ['platform' => 'android'])
            ->assertForbidden();

        $this->assertNull($victimEntry->fresh()->user_id, 'Unverified user must never claim an anonymous waitlist row');

        $this->deleteJson('/api/auth/account', ['password' => 'secret1234'])
            ->assertOk();

        $this->assertDatabaseHas('education_waitlist_entries', [
            'id' => $victimEntry->id,
            'email' => 'victim@example.com',
            'user_id' => null,
        ]);
    }

    public function test_c4_controller_guards_reject_unverified_user_even_without_route_middleware(): void
    {
        $attacker = User::factory()->unverified()->create(['email' => 'direct@example.com']);
        EducationWaitlistEntry::create([
            'user_id' => null,
            'name' => 'Direct Victim',
            'email' => 'direct@example.com',
            'platform' => 'ios',
        ]);

        $controller = app(EducationWaitlistController::class);

        $statusRequest = Request::create('/api/mobile/education-interest/status', 'GET');
        $statusRequest->setUserResolver(fn () => $attacker);
        try {
            $controller->status($statusRequest);
            $this->fail('Expected HttpException(403) from status()');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $storeRequest = Request::create('/api/mobile/education-interest', 'POST', ['platform' => 'ios']);
        $storeRequest->setUserResolver(fn () => $attacker);
        try {
            $controller->store($storeRequest);
            $this->fail('Expected HttpException(403) from store()');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->assertNull(EducationWaitlistEntry::first()->user_id);
    }

    public function test_c4_verified_user_can_read_and_register_waitlist_entry(): void
    {
        $entry = EducationWaitlistEntry::create([
            'user_id' => null,
            'name' => 'Legit User',
            'email' => 'legit@example.com',
            'platform' => 'ios',
        ]);
        $user = User::factory()->create(['email' => 'legit@example.com']);

        Sanctum::actingAs($user);

        $this->getJson('/api/mobile/education-interest/status')
            ->assertOk()
            ->assertJson(['registered' => true]);

        $this->postJson('/api/mobile/education-interest', ['platform' => 'ios'])
            ->assertOk()
            ->assertJson(['registered' => true, 'already_registered' => true]);

        $this->assertSame($user->id, $entry->fresh()->user_id);
    }

    // --------------------------------------------------------------- C5 tests

    public static function futureCancellationDays(): iterable
    {
        return [
            '1_day' => [1],
            '30_days' => [30],
            '365_days' => [365],
        ];
    }

    #[DataProvider('futureCancellationDays')]
    public function test_c5_delayed_cancellation_after_revocation_never_regrants_premium(int $futureDays): void
    {
        $user = User::factory()->create();
        $expiresAt = Carbon::now()->addDays($futureDays);

        $this->webhook([
            'type' => 'INITIAL_PURCHASE',
            'app_user_id' => (string) $user->id,
            'product_id' => 'pro_annual',
            'original_transaction_id' => 'tx_refunded',
            'expiration_at_ms' => $expiresAt->getTimestampMs(),
        ])->assertOk()->assertJson(['is_premium' => true]);

        $this->webhook([
            'type' => 'REVOCATION',
            'app_user_id' => (string) $user->id,
            'product_id' => 'pro_annual',
            'original_transaction_id' => 'tx_refunded',
            'expiration_at_ms' => $expiresAt->getTimestampMs(),
        ])->assertOk()->assertJson(['is_premium' => false]);

        $this->webhook([
            'type' => 'CANCELLATION',
            'app_user_id' => (string) $user->id,
            'product_id' => 'pro_annual',
            'original_transaction_id' => 'tx_refunded',
            'expiration_at_ms' => $expiresAt->getTimestampMs(),
        ])->assertOk()->assertJson(['is_premium' => false]);

        $this->assertFalse($user->fresh()->isPremium());
        $this->assertSame(
            0,
            SubscriptionAuditLog::where('user_id', $user->id)->where('action', 'webhook_cancelled')->count(),
        );

        // Delayed cancellation without original_transaction_id must also not re-grant.
        $this->webhook([
            'type' => 'CANCELLATION',
            'app_user_id' => (string) $user->id,
            'product_id' => 'pro_annual',
            'expiration_at_ms' => $expiresAt->getTimestampMs(),
        ])->assertOk()->assertJson(['is_premium' => false]);

        $this->assertFalse($user->fresh()->isPremium());
    }

    public function test_c5_cancellation_respects_provider_active_state_and_transaction_id(): void
    {
        $future = Carbon::now()->addDays(30);

        // Never-subscribed user stays free on future CANCELLATION.
        $free = User::factory()->create();
        $this->webhook([
            'type' => 'CANCELLATION',
            'app_user_id' => (string) $free->id,
            'product_id' => 'pro_monthly',
            'original_transaction_id' => 'tx_ghost',
            'expiration_at_ms' => $future->getTimestampMs(),
        ])->assertOk()->assertJson(['is_premium' => false]);
        $this->assertFalse($free->fresh()->isPremium());

        // Admin-only user is not converted to revenuecat on future CANCELLATION.
        $adminUser = User::factory()->create();
        $adminUntil = Carbon::now()->addDays(15);
        $adminUser->grantSubscription($adminUntil, 'vip_gift', User::ADMIN_PROVIDER);
        $this->webhook([
            'type' => 'CANCELLATION',
            'app_user_id' => (string) $adminUser->id,
            'product_id' => 'pro_monthly',
            'original_transaction_id' => 'tx_other',
            'expiration_at_ms' => $future->getTimestampMs(),
        ])->assertOk();
        $freshAdmin = $adminUser->fresh();
        $this->assertSame(User::ADMIN_PROVIDER, $freshAdmin->subscription_provider);
        $this->assertTrue($freshAdmin->premium_until->equalTo($adminUntil));

        // Active store user keeps existing tx when CANCELLATION references a different tx (even with later expiry).
        $active = User::factory()->create();
        $activeUntil = Carbon::now()->addDays(10);
        $active->grantSubscription($activeUntil, 'pro_monthly', User::STORE_PROVIDER, 'tx_current');
        $this->webhook([
            'type' => 'CANCELLATION',
            'app_user_id' => (string) $active->id,
            'product_id' => 'pro_annual',
            'original_transaction_id' => 'tx_different',
            'expiration_at_ms' => $future->getTimestampMs(),
        ])->assertOk();
        $freshActive = $active->fresh();
        $this->assertSame('tx_current', $freshActive->subscription_external_id);
        $this->assertSame('pro_monthly', $freshActive->subscription_plan_id);
        $this->assertTrue($freshActive->premium_until->equalTo($activeUntil));

        // Matching tx keeps access until expiry.
        $this->webhook([
            'type' => 'CANCELLATION',
            'app_user_id' => (string) $active->id,
            'product_id' => 'pro_monthly',
            'original_transaction_id' => 'tx_current',
            'expiration_at_ms' => $activeUntil->getTimestampMs(),
        ])->assertOk()->assertJson(['is_premium' => true]);
        $this->assertTrue($active->fresh()->premium_until->equalTo($activeUntil));

        // Null tx on active store sub preserves existing subscription_external_id.
        $this->webhook([
            'type' => 'CANCELLATION',
            'app_user_id' => (string) $active->id,
            'product_id' => 'pro_monthly',
            'expiration_at_ms' => $activeUntil->getTimestampMs(),
        ])->assertOk()->assertJson(['is_premium' => true]);
        $this->assertSame('tx_current', $active->fresh()->subscription_external_id);
    }

    public function test_c5_revocation_falling_back_to_admin_grant_is_not_overwritten_by_delayed_cancellation(): void
    {
        $user = User::factory()->create();
        $adminUntil = Carbon::now()->addDays(10);
        $storeUntil = Carbon::now()->addDays(30);

        $user->grantSubscription($adminUntil, 'vip_gift', User::ADMIN_PROVIDER);
        $user->grantSubscription($storeUntil, 'pro_monthly', User::STORE_PROVIDER, 'tx_store');

        $this->webhook([
            'type' => 'REVOCATION',
            'app_user_id' => (string) $user->id,
            'product_id' => 'pro_monthly',
            'original_transaction_id' => 'tx_store',
            'expiration_at_ms' => $storeUntil->getTimestampMs(),
        ])->assertOk();

        $this->webhook([
            'type' => 'CANCELLATION',
            'app_user_id' => (string) $user->id,
            'product_id' => 'pro_monthly',
            'original_transaction_id' => 'tx_store',
            'expiration_at_ms' => $storeUntil->getTimestampMs(),
        ])->assertOk();

        $fresh = $user->fresh();
        $this->assertTrue($fresh->isPremium());
        $this->assertSame(User::ADMIN_PROVIDER, $fresh->subscription_provider);
        $this->assertTrue($fresh->premium_until->equalTo($adminUntil));
    }

    // --------------------------------------------------------------- C6 tests

    public static function staleProductChangeCases(): iterable
    {
        return [
            'different_tx_3d' => ['tx_old', 3],
            'different_tx_30d' => ['tx_other', 30],
            'different_tx_180d' => ['tx_legacy', 180],
            'missing_tx' => [null, 3],
            'empty_tx' => ['', 3],
            'whitespace_tx' => ['   ', 3],
        ];
    }

    #[DataProvider('staleProductChangeCases')]
    public function test_c6_stale_or_unmatched_product_change_cannot_shorten_active_store_subscription(
        ?string $incomingTx,
        int $incomingDays,
    ): void {
        $user = User::factory()->create();
        $annualUntil = Carbon::now()->addYear();
        $user->grantSubscription($annualUntil, 'pro_annual', User::STORE_PROVIDER, 'tx_new');

        $event = [
            'type' => 'PRODUCT_CHANGE',
            'app_user_id' => (string) $user->id,
            'product_id' => 'pro_monthly',
            'expiration_at_ms' => Carbon::now()->addDays($incomingDays)->getTimestampMs(),
        ];
        if ($incomingTx !== null) {
            $event['original_transaction_id'] = $incomingTx;
        }

        $this->webhook($event)->assertOk()->assertJson(['is_premium' => true]);

        $fresh = $user->fresh();
        $this->assertTrue($fresh->premium_until->equalTo($annualUntil));
        $this->assertSame('pro_annual', $fresh->subscription_plan_id);
        $this->assertSame('tx_new', $fresh->subscription_external_id);
    }

    public function test_c6_same_tx_product_change_can_shorten_and_longer_other_tx_can_extend(): void
    {
        $user = User::factory()->create();
        $annualUntil = Carbon::now()->addYear();
        $downgradedUntil = Carbon::now()->addDays(30);
        $upgradedUntil = Carbon::now()->addYears(2);

        $user->grantSubscription($annualUntil, 'pro_annual', User::STORE_PROVIDER, 'tx_active');

        // Same transaction downgrade is allowed to shorten.
        $this->webhook([
            'type' => 'PRODUCT_CHANGE',
            'app_user_id' => (string) $user->id,
            'product_id' => 'pro_monthly',
            'original_transaction_id' => 'tx_active',
            'expiration_at_ms' => $downgradedUntil->getTimestampMs(),
        ])->assertOk()->assertJson(['is_premium' => true]);

        $fresh = $user->fresh();
        $this->assertTrue($fresh->premium_until->equalTo($downgradedUntil));
        $this->assertSame('pro_monthly', $fresh->subscription_plan_id);
        $this->assertSame('tx_active', $fresh->subscription_external_id);

        // Longer period from a newer transaction still extends.
        $this->webhook([
            'type' => 'PRODUCT_CHANGE',
            'app_user_id' => (string) $user->id,
            'product_id' => 'pro_annual',
            'original_transaction_id' => 'tx_upgraded',
            'expiration_at_ms' => $upgradedUntil->getTimestampMs(),
        ])->assertOk()->assertJson(['is_premium' => true]);

        $fresh = $user->fresh();
        $this->assertTrue($fresh->premium_until->equalTo($upgradedUntil));
        $this->assertSame('pro_annual', $fresh->subscription_plan_id);
        $this->assertSame('tx_upgraded', $fresh->subscription_external_id);
    }

    // --------------------------------------------------------------- C7 tests

    public static function shorterStoreGrantDays(): iterable
    {
        return [
            '1_day' => [1],
            '10_days' => [10],
            '30_days_equal_admin' => [30],
            '45_days_between_admin_and_store' => [45],
        ];
    }

    #[DataProvider('shorterStoreGrantDays')]
    public function test_c7_grant_subscription_preserves_longer_active_store_sub_over_remembered_admin(int $incomingDays): void
    {
        $user = User::factory()->create();
        $adminUntil = Carbon::now()->addDays(30);
        $storeUntil = Carbon::now()->addDays(60);

        $user->grantSubscription($adminUntil, 'vip_gift', User::ADMIN_PROVIDER);
        $user->grantSubscription($storeUntil, 'pro_annual', User::STORE_PROVIDER, 'tx_new_60d');

        $user->grantSubscription(
            expiresAt: Carbon::now()->addDays($incomingDays),
            planId: 'pro_monthly',
            provider: User::STORE_PROVIDER,
            externalId: 'tx_old_short',
            allowShorten: false,
        );

        $fresh = $user->fresh();
        $this->assertTrue($fresh->isPremium());
        $this->assertTrue($fresh->premium_until->equalTo($storeUntil));
        $this->assertSame(User::STORE_PROVIDER, $fresh->subscription_provider);
        $this->assertSame('pro_annual', $fresh->subscription_plan_id);
        $this->assertSame('tx_new_60d', $fresh->subscription_external_id);
        $this->assertTrue($fresh->admin_premium_until->equalTo($adminUntil));
    }

    public function test_c7_allow_shorten_true_respects_remembered_admin_floor(): void
    {
        $user = User::factory()->create();
        $adminUntil = Carbon::now()->addDays(30);
        $storeUntil = Carbon::now()->addDays(60);

        $user->grantSubscription($adminUntil, 'vip_gift', User::ADMIN_PROVIDER);
        $user->grantSubscription($storeUntil, 'pro_annual', User::STORE_PROVIDER, 'tx_new_60d');

        // Shortening to +45d (above admin +30d) updates the store sub while keeping admin remembered.
        $midUntil = Carbon::now()->addDays(45);
        $user->grantSubscription($midUntil, 'pro_monthly', User::STORE_PROVIDER, 'tx_new_60d', allowShorten: true);
        $fresh = $user->fresh();
        $this->assertTrue($fresh->premium_until->equalTo($midUntil));
        $this->assertSame(User::STORE_PROVIDER, $fresh->subscription_provider);
        $this->assertSame('pro_monthly', $fresh->subscription_plan_id);
        $this->assertSame('tx_new_60d', $fresh->subscription_external_id);
        $this->assertTrue($fresh->admin_premium_until->equalTo($adminUntil));

        // Shortening to +10d (below admin +30d) falls back to the running admin grant.
        $user->grantSubscription(Carbon::now()->addDays(10), 'pro_monthly', User::STORE_PROVIDER, 'tx_new_60d', allowShorten: true);
        $fresh = $user->fresh();
        $this->assertTrue($fresh->premium_until->equalTo($adminUntil));
        $this->assertSame(User::ADMIN_PROVIDER, $fresh->subscription_provider);
        $this->assertSame('vip_gift', $fresh->subscription_plan_id);
        $this->assertNull($fresh->subscription_external_id);
    }

    public function test_c7_end_to_end_webhook_replay_does_not_collapse_store_sub_to_remembered_admin(): void
    {
        $user = User::factory()->create();
        $adminUntil = Carbon::now()->addDays(30);
        $storeUntil = Carbon::now()->addDays(60);

        $user->grantSubscription($adminUntil, 'vip_gift', User::ADMIN_PROVIDER);
        $user->grantSubscription($storeUntil, 'pro_annual', User::STORE_PROVIDER, 'tx_new_60d');

        $this->webhook([
            'type' => 'INITIAL_PURCHASE',
            'app_user_id' => (string) $user->id,
            'product_id' => 'pro_monthly',
            'original_transaction_id' => 'tx_old_10d',
            'expiration_at_ms' => Carbon::now()->addDays(10)->getTimestampMs(),
        ])->assertOk()->assertJson(['is_premium' => true]);

        $fresh = $user->fresh();
        $this->assertTrue($fresh->premium_until->equalTo($storeUntil));
        $this->assertSame(User::STORE_PROVIDER, $fresh->subscription_provider);
        $this->assertSame('tx_new_60d', $fresh->subscription_external_id);
    }

    public function test_c7_remembered_admin_still_applies_when_no_longer_active_store_period_exists(): void
    {
        // Active admin (+30d) takes over when store period has already ended (-1d).
        $user = User::factory()->create();
        $adminUntil = Carbon::now()->addDays(30);
        $user->forceFill([
            'is_premium' => false,
            'premium_until' => Carbon::now()->subDay(),
            'subscription_provider' => User::STORE_PROVIDER,
            'subscription_external_id' => 'tx_expired',
            'admin_premium_until' => $adminUntil,
            'admin_plan_id' => 'vip_gift',
        ])->save();

        $user->grantSubscription(Carbon::now()->addDays(10), 'pro_monthly', User::STORE_PROVIDER, 'tx_short', allowShorten: false);
        $fresh = $user->fresh();
        $this->assertTrue($fresh->premium_until->equalTo($adminUntil));
        $this->assertSame(User::ADMIN_PROVIDER, $fresh->subscription_provider);
        $this->assertNull($fresh->subscription_external_id);

        // Expired remembered admin (-5d) never interferes with active store (+60d).
        $user2 = User::factory()->create();
        $storeUntil = Carbon::now()->addDays(60);
        $user2->forceFill([
            'is_premium' => true,
            'premium_until' => $storeUntil,
            'subscription_provider' => User::STORE_PROVIDER,
            'subscription_plan_id' => 'pro_annual',
            'subscription_external_id' => 'tx_60d',
            'admin_premium_until' => Carbon::now()->subDays(5),
            'admin_plan_id' => 'vip_gift',
        ])->save();

        $user2->grantSubscription(Carbon::now()->addDays(10), 'pro_monthly', User::STORE_PROVIDER, 'tx_old', allowShorten: false);
        $fresh2 = $user2->fresh();
        $this->assertTrue($fresh2->premium_until->equalTo($storeUntil));
        $this->assertSame(User::STORE_PROVIDER, $fresh2->subscription_provider);
        $this->assertSame('tx_60d', $fresh2->subscription_external_id);
    }
}
