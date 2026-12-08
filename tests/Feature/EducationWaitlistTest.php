<?php

namespace Tests\Feature;

use App\Models\EducationWaitlistEntry;
use App\Models\User;
use App\Models\UserFcmToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EducationWaitlistTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_EMAIL = 'admin@sirati.test';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.admin.emails' => [self::ADMIN_EMAIL]]);
    }

    public function test_education_interest_endpoints_require_authentication(): void
    {
        $this->getJson('/api/mobile/education-interest/status')->assertUnauthorized();
        $this->postJson('/api/mobile/education-interest', ['platform' => 'ios'])->assertUnauthorized();
    }

    public function test_signed_in_user_registers_once_and_cannot_duplicate(): void
    {
        $user = User::factory()->create([
            'name' => 'أحمد العتيبي',
            'email' => 'Ahmed@Example.com',
            'phone' => '+966501234567',
            'location' => 'الرياض',
        ]);

        Sanctum::actingAs($user);

        $this->getJson('/api/mobile/education-interest/status')
            ->assertOk()
            ->assertJson(['registered' => false]);

        $this->postJson('/api/mobile/education-interest', [
            'platform' => 'ios',
            'app_version' => '1.4.0',
        ])
            ->assertCreated()
            ->assertJson([
                'registered' => true,
                'already_registered' => false,
            ]);

        // Second submission is idempotent and does not create a duplicate row.
        $this->postJson('/api/mobile/education-interest', [
            'platform' => 'android',
        ])
            ->assertOk()
            ->assertJson([
                'registered' => true,
                'already_registered' => true,
            ]);

        $this->getJson('/api/mobile/education-interest/status')
            ->assertOk()
            ->assertJson(['registered' => true]);

        $this->assertSame(1, EducationWaitlistEntry::count());
        $this->assertDatabaseHas('education_waitlist_entries', [
            'user_id' => $user->id,
            'name' => 'أحمد العتيبي',
            'phone' => '+966501234567',
            'email' => 'ahmed@example.com',
            'region' => 'الرياض',
            'platform' => 'ios',
            'app_version' => '1.4.0',
        ]);
    }

    public function test_platform_falls_back_to_latest_fcm_token_when_omitted(): void
    {
        $user = User::factory()->create(['location' => 'جدة']);
        UserFcmToken::create([
            'user_id' => $user->id,
            'token' => 'test-token-android-12345',
            'platform' => 'android',
            'is_active' => true,
            'last_seen_at' => now(),
        ]);

        Sanctum::actingAs($user);

        $this->postJson('/api/mobile/education-interest', [])
            ->assertCreated()
            ->assertJson(['registered' => true]);

        $this->assertDatabaseHas('education_waitlist_entries', [
            'user_id' => $user->id,
            'platform' => 'android',
            'region' => 'جدة',
        ]);
    }

    public function test_admin_waitlist_tab_and_csv_export_are_admin_only_and_filterable(): void
    {
        $admin = User::factory()->create(['email' => self::ADMIN_EMAIL]);
        $member = User::factory()->create(['email' => 'member@sirati.test']);

        EducationWaitlistEntry::create([
            'name' => 'سارة القحطاني',
            'phone' => '+966559998877',
            'email' => 'sara@example.com',
            'region' => 'الدمام',
            'platform' => 'ios',
        ]);
        EducationWaitlistEntry::create([
            'name' => 'خالد الحربي',
            'phone' => '+966501112233',
            'email' => 'khaled@example.com',
            'region' => 'جدة',
            'platform' => 'android',
        ]);

        // Access control
        $this->get(route('admin.education-waitlist.index'))->assertRedirect(route('login'));
        $this->actingAs($member)->get(route('admin.education-waitlist.index'))->assertForbidden();
        $this->actingAs($member)->get(route('admin.education-waitlist.export'))->assertForbidden();

        // Admin index shows all fields
        $this->actingAs($admin)
            ->get(route('admin.education-waitlist.index'))
            ->assertOk()
            ->assertSee('سارة القحطاني')
            ->assertSee('+966559998877')
            ->assertSee('sara@example.com')
            ->assertSee('الدمام')
            ->assertSee('خالد الحربي')
            ->assertSee('جدة');

        // Platform filter
        $this->actingAs($admin)
            ->get(route('admin.education-waitlist.index', ['platform' => 'ios']))
            ->assertOk()
            ->assertSee('سارة القحطاني')
            ->assertDontSee('خالد الحربي');

        // Region search filter
        $this->actingAs($admin)
            ->get(route('admin.education-waitlist.index', ['q' => 'جدة']))
            ->assertOk()
            ->assertSee('خالد الحربي')
            ->assertDontSee('سارة القحطاني');

        // CSV export
        $response = $this->actingAs($admin)->get(route('admin.education-waitlist.export', ['platform' => 'android']));
        $response->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString('خالد الحربي', $csv);
        $this->assertStringContainsString('ANDROID', $csv);
        $this->assertStringNotContainsString('سارة القحطاني', $csv);
    }

    public function test_csv_export_neutralizes_formula_injection(): void
    {
        $admin = User::factory()->create(['email' => self::ADMIN_EMAIL]);
        EducationWaitlistEntry::create([
            'name' => '=CMD|calc',
            'phone' => '+966501234567',
            'email' => 'attacker@example.com',
            'region' => '@SUM(A1:A2)',
            'platform' => 'ios',
        ]);

        $csv = $this->actingAs($admin)
            ->get(route('admin.education-waitlist.export'))
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString("'=CMD|calc", $csv);
        $this->assertStringContainsString("'+966501234567", $csv);
        $this->assertStringContainsString("'@SUM(A1:A2)", $csv);
    }

    public function test_deleting_user_account_cascades_waitlist_entry_and_array_query_params_do_not_crash(): void
    {
        $admin = User::factory()->create(['email' => self::ADMIN_EMAIL]);
        $user = User::factory()->create(['password' => bcrypt('secret1234')]);

        Sanctum::actingAs($user);
        $this->postJson('/api/mobile/education-interest', ['platform' => 'ios'])->assertCreated();
        $this->assertSame(1, EducationWaitlistEntry::where('user_id', $user->id)->count());

        $this->deleteJson('/api/auth/account', ['password' => 'secret1234'])->assertOk();
        $this->assertSame(0, EducationWaitlistEntry::where('user_id', $user->id)->count());
        $this->assertSame(0, EducationWaitlistEntry::count());

        // Array query params on admin routes must not trigger 500 TypeError
        $this->actingAs($admin)
            ->get('/admin?range[]=custom&from[]=2026-11-01&to[]=2026-11-10')
            ->assertOk();
        $this->actingAs($admin)
            ->get('/admin/education-waitlist?q[]=test&platform[]=ios&from[]=2026-11-01')
            ->assertOk();
    }
}
