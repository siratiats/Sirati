<?php

namespace Tests\Feature;

use App\Enums\AiStatus;
use App\Models\CvAnalysis;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Services\I18n\ServerText;
use App\Services\Subscriptions\SubscriptionGate;
use Database\Seeders\CvTemplateSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The paywall ships switched off. These tests pin both states: the current
 * production behaviour (nothing gated) and the behaviour after
 * MONETIZATION_ENABLED is flipped on once App Store products go live.
 */
class SubscriptionPaywallTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CvTemplateSeeder::class);
    }

    // ------------------------------------------------- enforcement disabled

    public function test_nothing_is_gated_while_monetization_is_disabled(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $cv = $this->cv($user);

        $this->get("/api/generated-cvs/{$cv->id}/download")->assertOk();
    }

    public function test_free_user_sees_the_whole_analysis_while_disabled(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $analysis = $this->analysis($user);

        $this->getJson("/api/cv-analyses/{$analysis->id}")
            ->assertOk()
            ->assertJsonCount(4, 'data.quick_wins')
            ->assertJsonPath('data.access.is_locked', false)
            ->assertJsonPath('data.ai_feedback', 'Full AI advice.');
    }

    // -------------------------------------------------- enforcement enabled

    public function test_free_user_cannot_download_but_gets_the_plans(): void
    {
        $this->enforceMonetization();

        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $cv = $this->cv($user);

        $response = $this->getJson("/api/generated-cvs/{$cv->id}/download");

        $response->assertStatus(402)
            ->assertJsonPath('error', 'subscription_required')
            ->assertJsonPath('feature', 'cv_download')
            ->assertJsonPath('paywall.trial_days', 0)
            ->assertJsonCount(3, 'paywall.plans')
            ->assertJsonPath('paywall.plans.0.product_id', 'com.sirati.pro.monthly')
            ->assertJsonPath('paywall.plans.0.trial_days', 0)
            ->assertJsonPath('paywall.plans.0.vault_max_files', 50)
            ->assertJsonPath('paywall.plans.1.trial_days', 0)
            ->assertJsonPath('paywall.plans.1.vault_max_files', 80)
            ->assertJsonPath('paywall.plans.2.trial_days', 0)
            ->assertJsonPath('paywall.plans.2.vault_max_files', 120);
    }

    public function test_subscriber_can_download(): void
    {
        $this->enforceMonetization();

        $user = User::factory()->create();
        $user->grantSubscription(Carbon::now()->addMonth(), 'monthly');
        Sanctum::actingAs($user);
        $cv = $this->cv($user);

        $this->get("/api/generated-cvs/{$cv->id}/download")->assertOk();
    }

    public function test_expired_subscription_is_treated_as_free(): void
    {
        $this->enforceMonetization();

        $user = User::factory()->create();
        $user->grantSubscription(Carbon::now()->subDay(), 'monthly');
        Sanctum::actingAs($user);
        $cv = $this->cv($user);

        $this->getJson("/api/generated-cvs/{$cv->id}/download")->assertStatus(402);
    }

    public function test_unfinished_cv_still_fails_quality_check_before_the_paywall(): void
    {
        $this->enforceMonetization();

        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $cv = $this->cv($user, ['ai_status' => AiStatus::Queued]);

        // 409, not 402: never sell a subscription for a CV that is not ready.
        $this->getJson("/api/generated-cvs/{$cv->id}/download")->assertStatus(409);
    }

    public function test_preview_stays_free_and_is_watermarked_for_free_users(): void
    {
        $this->enforceMonetization();

        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $cv = $this->cv($user);

        $this->getJson("/api/generated-cvs/{$cv->id}/preview")
            ->assertOk()
            ->assertJsonPath('data.is_watermarked', true)
            ->assertJsonPath('data.can_download', false);
    }

    public function test_preview_is_clean_for_subscribers(): void
    {
        $this->enforceMonetization();

        $user = User::factory()->create();
        $user->grantSubscription(Carbon::now()->addMonth(), 'monthly');
        Sanctum::actingAs($user);
        $cv = $this->cv($user);

        $this->getJson("/api/generated-cvs/{$cv->id}/preview")
            ->assertOk()
            ->assertJsonPath('data.is_watermarked', false)
            ->assertJsonPath('data.can_download', true);
    }

    public function test_analysis_is_truncated_and_reports_what_is_hidden(): void
    {
        $this->enforceMonetization();

        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $analysis = $this->analysis($user);

        $response = $this->getJson("/api/cv-analyses/{$analysis->id}");

        $response->assertOk()
            // Score stays free - it is the hook.
            ->assertJsonPath('data.score_total', 62)
            ->assertJsonPath('data.grade', 'C')
            ->assertJsonCount(2, 'data.criteria')
            // Advice is the product.
            ->assertJsonCount(1, 'data.quick_wins')
            ->assertJsonCount(2, 'data.strengths')
            ->assertJsonCount(0, 'data.keywords_missing')
            ->assertJsonPath('data.ai_feedback', null)
            ->assertJsonPath('data.access.is_locked', true)
            ->assertJsonPath('data.access.hidden.quick_wins', 3)
            ->assertJsonPath('data.access.hidden.keywords_missing', 4);

        // 1 strength + 3 quick wins + 4 keywords + 1 feedback.
        $this->assertSame(9, $response->json('data.access.hidden_total'));
    }

    public function test_subscriber_sees_the_full_analysis(): void
    {
        $this->enforceMonetization();

        $user = User::factory()->create();
        $user->grantSubscription(Carbon::now()->addMonth(), 'monthly');
        Sanctum::actingAs($user);
        $analysis = $this->analysis($user);

        $this->getJson("/api/cv-analyses/{$analysis->id}")
            ->assertOk()
            ->assertJsonCount(4, 'data.quick_wins')
            ->assertJsonCount(4, 'data.keywords_missing')
            ->assertJsonPath('data.ai_feedback', 'Full AI advice.')
            ->assertJsonPath('data.access.is_locked', false);
    }

    public function test_enhancement_endpoints_require_a_subscription(): void
    {
        $this->enforceMonetization();

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/generated-cvs/enhance-field', [
            'field' => 'summary',
            'draft' => 'I am a backend developer with five years of experience.',
            'job_title' => 'Backend Developer',
            'language' => 'en',
        ])->assertStatus(402)->assertJsonPath('feature', 'ai_enhancement');

        $this->postJson('/api/generated-cvs/enhance-job-description', [
            'target_job_title' => 'Backend Developer',
            'language' => 'en',
        ])->assertStatus(402)->assertJsonPath('feature', 'ai_enhancement');
    }

    public function test_free_daily_cv_quota_is_enforced(): void
    {
        $this->enforceMonetization();
        config(['monetization.free.daily_cv_generations' => 1]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->cv($user);

        $this->postJson('/api/generated-cvs', $this->cvPayload())
            ->assertStatus(402)
            ->assertJsonPath('feature', 'daily_cv_quota')
            ->assertJsonPath('paywall.limit', 1);
    }

    public function test_subscriber_has_no_daily_cv_quota(): void
    {
        $this->enforceMonetization();
        config(['monetization.free.daily_cv_generations' => 1]);

        $user = User::factory()->create();
        $user->grantSubscription(Carbon::now()->addMonth(), 'monthly');
        Sanctum::actingAs($user);
        $this->cv($user);

        $this->postJson('/api/generated-cvs', $this->cvPayload())->assertStatus(201);
    }

    public function test_duplicate_also_consumes_the_quota(): void
    {
        $this->enforceMonetization();
        config(['monetization.free.daily_cv_generations' => 1]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $cv = $this->cv($user);

        $this->postJson("/api/generated-cvs/{$cv->id}/duplicate")
            ->assertStatus(402)
            ->assertJsonPath('feature', 'daily_cv_quota');
    }

    /**
     * The quota counts CVs created today, not CVs that still exist: deleting
     * one never frees a slot, whatever the limit and however it was made.
     */
    public function test_deleting_a_cv_never_gives_back_a_daily_slot(): void
    {
        $this->enforceMonetization();

        foreach ([1, 2, 3] as $limit) {
            config(['monetization.free.daily_cv_generations' => $limit]);
            $user = User::factory()->create();
            Sanctum::actingAs($user);

            $first = $this->postJson('/api/generated-cvs', $this->cvPayload())
                ->assertStatus(201)->json('data.id');
            $made = [$first];
            while (count($made) < $limit) {
                $made[] = $this->postJson("/api/generated-cvs/{$first}/duplicate")
                    ->assertStatus(201)->json('data.id');
            }

            foreach ($made as $id) {
                $this->deleteJson("/api/generated-cvs/{$id}")->assertSuccessful();
            }
            $this->assertSame(0, GeneratedCv::where('user_id', $user->id)->count());

            $this->postJson('/api/generated-cvs', $this->cvPayload())
                ->assertStatus(402)
                ->assertJsonPath('feature', 'daily_cv_quota')
                ->assertJsonPath('paywall.used', $limit, "limit {$limit}");
        }
    }

    public function test_cvs_made_and_deleted_on_an_earlier_day_do_not_count_today(): void
    {
        $this->enforceMonetization();
        config(['monetization.free.daily_cv_generations' => 1]);
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->travelTo(Carbon::now()->subDay()->startOfDay()->addHours(23)->addMinutes(59));
        $id = $this->postJson('/api/generated-cvs', $this->cvPayload())->assertStatus(201)->json('data.id');
        $this->deleteJson("/api/generated-cvs/{$id}")->assertSuccessful();

        $this->travelBack();
        $this->travelTo(Carbon::now()->startOfDay()->addMinute());
        $this->postJson('/api/generated-cvs', $this->cvPayload())->assertStatus(201);
        $this->postJson('/api/generated-cvs', $this->cvPayload())->assertStatus(402);
    }

    /** Every creation path: if the log can't be written, no CV is created. */
    public function test_a_cv_is_never_created_without_its_creation_log(): void
    {
        // Premium skips the quota check, so the request reaches the insert.
        $this->enforceMonetization();
        $user = User::factory()->create();
        $user->grantSubscription(Carbon::now()->addMonth(), 'monthly');
        Sanctum::actingAs($user);
        $source = $this->cv($user);
        $before = GeneratedCv::count();

        $logs = DB::table('cv_creations')->count();
        // The log write fails as a database error would (no DDL here: a
        // dropped table would end the test transaction on MariaDB).
        GeneratedCv::created(function (): void {
            throw new QueryException('testing', 'insert into cv_creations', [], new \PDOException('log write failed'));
        });

        $this->postJson('/api/generated-cvs', $this->cvPayload())->assertServerError();
        $this->postJson('/api/generated-cvs', $this->cvPayload(), ['Idempotency-Key' => 'k-1'])
            ->assertServerError();
        $this->postJson("/api/generated-cvs/{$source->id}/duplicate")->assertServerError();

        $this->assertSame($before, GeneratedCv::count());
        $this->assertSame($logs, DB::table('cv_creations')->count());
    }

    /**
     * My CVs reports the same download answer the PDF link gives, and a
     * locked link opened in a browser gets a readable page, not a bare 402.
     */
    public function test_my_cvs_download_flag_matches_what_the_pdf_link_does(): void
    {
        foreach ([[true, false], [true, true], [false, false]] as [$enforced, $premium]) {
            $enforced ? $this->enforceMonetization() : config(['monetization.enabled' => false]);
            $user = User::factory()->create();
            if ($premium) {
                $user->grantSubscription(Carbon::now()->addMonth(), 'monthly');
            }
            Sanctum::actingAs($user);
            $cv = $this->cv($user, ['ai_status' => AiStatus::Completed]);

            $item = collect($this->getJson('/api/mobile/my-cvs?lang=en')->assertOk()->json('data.items'))
                ->firstWhere('id', $cv->id);
            $allowed = ! $enforced || $premium;
            $this->assertSame($allowed, $item['can_download'], "enforced={$enforced} premium={$premium}");

            $page = $this->get(URL::temporarySignedRoute('api.generated-cvs.pdf', now()->addHour(), ['generatedCv' => $cv->id]));
            if ($allowed) {
                $this->assertNotSame(402, $page->status());
            } else {
                $page->assertStatus(402)
                    ->assertSee(ServerText::t('serverPaywallTitle', [], 'ar'))
                    ->assertSee(ServerText::t('serverPaywallTitle', [], 'en'));
                $this->assertStringStartsWith('text/html', (string) $page->headers->get('content-type'));
            }
        }
    }

    /** Only App Store access can be managed in Apple's settings. */
    public function test_subscription_state_says_where_access_comes_from(): void
    {
        $this->enforceMonetization();
        $gate = app(SubscriptionGate::class);

        $free = User::factory()->create();
        $this->assertNull($gate->stateFor($free)['source']);
        $this->assertNull($gate->stateFor(null)['source']);

        $store = User::factory()->create();
        $store->grantSubscription(Carbon::now()->addMonth(), 'com.sirati.pro.monthly', User::STORE_PROVIDER);
        $this->assertSame('store', $gate->stateFor($store->refresh())['source']);

        foreach (['admin', 'manual', 'admin_override', ''] as $provider) {
            $user = User::factory()->create();
            $user->grantSubscription(Carbon::now()->addMonth(), 'monthly', $provider);
            $this->assertSame('admin', $gate->stateFor($user->refresh())['source'], "provider {$provider}");
        }
    }

    public function test_deleting_the_account_removes_its_cv_creation_log(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->cv($user);
        $this->cv($other);
        $this->assertDatabaseCount('cv_creations', 2);

        $user->delete();

        $this->assertDatabaseMissing('cv_creations', ['user_id' => $user->id]);
        $this->assertDatabaseHas('cv_creations', ['user_id' => $other->id]);
    }

    // ------------------------------------------------------------- catalogue

    public function test_plans_endpoint_is_public(): void
    {
        $plans = $this->getJson('/api/mobile/subscription-plans')
            ->assertOk()
            ->assertJsonPath('data.currency', 'SAR')
            ->json('data.plans');

        // The App Store Connect product identifiers the app buys, in paywall order.
        $this->assertSame(
            ['com.sirati.pro.monthly', 'com.sirati.pro.semiannual', 'com.sirati.pro.annual'],
            array_column($plans, 'product_id'),
        );
        $configured = config('monetization.plans');
        foreach ($plans as $i => $plan) {
            $this->assertSame($configured[$i]['key'], $plan['key']);
            $this->assertEquals($configured[$i]['price'], $plan['price'], $plan['key']);
            // The per-month price is the plan price spread over its months, to the cent.
            $this->assertEqualsWithDelta(
                $plan['price'],
                $plan['price_per_month'] * $plan['period_months'],
                0.005 * $plan['period_months'],
                $plan['key'],
            );
        }
    }

    public function test_all_subscription_plans_have_no_free_trial_and_expose_tiered_vault_limits(): void
    {
        $response = $this->getJson('/api/mobile/subscription-plans')
            ->assertOk()
            ->assertJsonPath('data.currency', 'SAR')
            ->assertJsonPath('data.trial_days', 0);

        $plans = $response->json('data.plans');
        $byKey = [];
        foreach ($plans as $plan) {
            $byKey[$plan['key']] = $plan;
        }

        $this->assertSame(['monthly', 'semiannual', 'annual'], array_keys($byKey));

        $this->assertSame('P1M', $byKey['monthly']['period']);
        $this->assertEquals(19.99, $byKey['monthly']['price']);
        $this->assertFalse($byKey['monthly']['is_default']);
        $this->assertSame(0, $byKey['monthly']['trial_days']);
        $this->assertSame(50, $byKey['monthly']['vault_max_files']);
        $this->assertSame(150, $byKey['monthly']['vault_max_storage_mb']);

        $this->assertSame('P6M', $byKey['semiannual']['period']);
        $this->assertEquals(99.00, $byKey['semiannual']['price']);
        $this->assertTrue($byKey['semiannual']['is_default']);
        $this->assertSame(0, $byKey['semiannual']['trial_days']);
        $this->assertSame(80, $byKey['semiannual']['vault_max_files']);
        $this->assertSame(300, $byKey['semiannual']['vault_max_storage_mb']);

        $this->assertSame('P1Y', $byKey['annual']['period']);
        $this->assertEquals(179.99, $byKey['annual']['price']);
        $this->assertFalse($byKey['annual']['is_default']);
        $this->assertSame(0, $byKey['annual']['trial_days']);
        $this->assertSame(120, $byKey['annual']['vault_max_files']);
        $this->assertSame(500, $byKey['annual']['vault_max_storage_mb']);

        $trialPlanKeys = array_values(array_map(
            static fn (array $p): string => $p['key'],
            array_filter($plans, static fn (array $p): bool => ($p['trial_days'] ?? 0) > 0),
        ));
        $this->assertSame([], $trialPlanKeys);
    }

    public function test_plan_trial_days_clamps_negative_and_omitted_values_to_zero(): void
    {
        $cases = [
            ['key' => 'omitted', 'raw' => null, 'expected' => 0, 'include' => false],
            ['key' => 'null_val', 'raw' => null, 'expected' => 0, 'include' => true],
            ['key' => 'neg_many', 'raw' => -30, 'expected' => 0, 'include' => true],
            ['key' => 'neg_one', 'raw' => -1, 'expected' => 0, 'include' => true],
            ['key' => 'zero', 'raw' => 0, 'expected' => 0, 'include' => true],
            ['key' => 'one', 'raw' => 1, 'expected' => 1, 'include' => true],
            ['key' => 'week', 'raw' => 7, 'expected' => 7, 'include' => true],
            ['key' => 'fortnight', 'raw' => 14, 'expected' => 14, 'include' => true],
        ];

        $configuredPlans = array_map(static function (array $case): array {
            $plan = [
                'key' => $case['key'],
                'product_id' => 'com.sirati.pro.'.$case['key'],
                'period' => 'P1M',
                'period_months' => 1,
                'price' => 19.99,
                'name_key' => 'serverPlanMonthlyName',
                'badge_key' => null,
                'is_default' => false,
            ];
            if ($case['include']) {
                $plan['trial_days'] = $case['raw'];
            }

            return $plan;
        }, $cases);

        config(['monetization.plans' => $configuredPlans]);

        $gate = app(SubscriptionGate::class);
        $plans = $gate->plans();

        foreach ($cases as $i => $case) {
            $this->assertSame($case['expected'], $plans[$i]['trial_days'], $case['key']);
        }

        foreach ([-10, -1, 0, 3, 14] as $topLevel) {
            config(['monetization.trial_days' => $topLevel]);
            $this->assertSame(max(0, $topLevel), $gate->trialDays());
        }
    }

    public function test_me_reports_the_entitlement_state(): void
    {
        $this->enforceMonetization();

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.subscription.is_subscribed', false)
            ->assertJsonPath('data.subscription.can_download', false)
            ->assertJsonPath('data.subscription.jobs_free', true)
            ->assertJsonPath('data.subscription.quota.cv.limit', 1);
    }

    // --------------------------------------------------------------- helpers

    /**
     * @return array<string, mixed>
     */
    private function cvPayload(): array
    {
        return [
            'full_name' => 'Sara Ahmed',
            'email' => 'sara@example.com',
            'phone' => '+966500000000',
            'target_job_title' => 'Engineer',
            'language' => 'en',
            'summary_input' => 'Backend developer',
            'skills_input' => 'Laravel, PHP',
            'experience_input' => "Engineer, Acme, 2020 - 2022\n- Built and shipped internal REST APIs used by three product teams.\n- Cut p95 latency by 40 percent.",
            'education_input' => 'BSc Computer Science',
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function cv(User $user, array $overrides = []): GeneratedCv
    {
        return GeneratedCv::create(array_merge([
            'user_id' => $user->id,
            'full_name' => 'Sara Ahmed',
            'email' => 'sara@example.com',
            'phone' => '+966500000000',
            'linkedin' => null,
            'location' => 'Riyadh',
            'target_job_title' => 'Engineer',
            'language' => 'en',
            'summary_input' => 'Backend developer',
            'skills_input' => 'Laravel, PHP',
            'experience_input' => "Engineer, Acme, 2020 - 2022\n- Built and shipped internal REST APIs used by three product teams.\n- Cut p95 latency by 40 percent.",
            'education_input' => 'BSc Computer Science',
            'generated_markdown' => "## Experience\nEngineer, Acme, 2020 - 2022\n- Built APIs.",
            'form_payload' => [],
            'ai_status' => AiStatus::Completed,
            'score_total' => 80,
            'grade' => 'B',
        ], $overrides));
    }

    private function analysis(User $user): CvAnalysis
    {
        return CvAnalysis::create([
            'user_id' => $user->id,
            'target_job_title' => 'Engineer',
            'input_method' => 'text',
            'resume_text' => 'Backend developer with five years of experience building APIs.',
            'raw_text' => 'Backend developer with five years of experience.',
            'score_total' => 62,
            'grade' => 'C',
            'job_match' => 55,
            'criteria' => [
                'format' => ['score' => 3, 'max' => 15, 'label' => 'Format'],
                'keywords' => ['score' => 13, 'max' => 30, 'label' => 'Keywords'],
            ],
            'strengths' => ['S1', 'S2', 'S3'],
            'weaknesses' => ['W1', 'W2'],
            'keywords_found' => ['php', 'laravel'],
            'keywords_missing' => ['docker', 'aws', 'redis', 'kafka'],
            'quick_wins' => ['Q1', 'Q2', 'Q3', 'Q4'],
            'ai_status' => AiStatus::Completed,
            'ai_feedback' => 'Full AI advice.',
        ]);
    }
}
