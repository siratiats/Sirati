<?php

namespace Tests\Feature;

use App\Jobs\SendPushNotificationJob;
use App\Models\JobNews;
use App\Models\JobTitle;
use App\Models\NotificationDecision;
use App\Models\User;
use App\Models\UserFcmToken;
use App\Services\AtsScoringService;
use App\Services\FirebaseNotificationService;
use App\Services\Notifications\NotificationPreferenceService;
use App\Services\Notifications\NotificationTemplateService;
use App\Services\Notifications\SmartJobAlertService;
use App\Services\Notifications\SmartJobMatchScorer;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class FieldJobAlertNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'smart_notifications.enabled' => true,
            'smart_notifications.smart_job_alert_min_percent' => 75,
            'smart_notifications.smart_job_alert_max_per_day' => 1,
            'smart_notifications.minimum_gap_hours' => 24,
            'smart_notifications.default_max_per_week' => 4,
            'smart_notifications.delivery_window_minutes' => 120,
            'smart_notifications.recent_activity_hours' => 3,
        ]);
    }

    public function test_all_canonical_categories_resolve_bilingual_field_labels_and_general_returns_null(): void
    {
        $canonicalCategories = array_keys(AtsScoringService::jobKeywords());
        $templates = app(NotificationTemplateService::class);

        foreach ($canonicalCategories as $category) {
            if ($category === 'general') {
                $this->assertNull(NotificationTemplateService::categoryFieldLabel($category, 'ar'));
                $this->assertNull(NotificationTemplateService::categoryFieldLabel($category, 'en'));
                continue;
            }

            $arLabel = NotificationTemplateService::categoryFieldLabel($category, 'ar');
            $enLabel = NotificationTemplateService::categoryFieldLabel($category, 'en');

            $this->assertNotNull($arLabel, "Missing Arabic field label for category: {$category}");
            $this->assertNotNull($enLabel, "Missing English field label for category: {$category}");
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $arLabel, "Arabic label should contain Arabic script: {$category}");
            $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', $enLabel, "English label should not contain Arabic script: {$category}");

            $arAlert = $templates->fieldJobAlert('Senior Specialist '.Str::random(4), $category, 'Acme Co', 'الرياض', 'ar');
            $enAlert = $templates->fieldJobAlert('Senior Specialist '.Str::random(4), $category, 'Acme Co', 'Riyadh', 'en');

            $this->assertSame("وظيفة جديدة في {$arLabel}", $arAlert['title']);
            $this->assertSame("New job in {$enLabel}", $enAlert['title']);
            $this->assertStringNotContainsString('{', $arAlert['title'].$arAlert['body']);
            $this->assertStringNotContainsString('{', $enAlert['title'].$enAlert['body']);
        }

        foreach ([null, '', 'general', 'unknown_field'] as $fallbackCategory) {
            $this->assertNull(NotificationTemplateService::categoryFieldLabel($fallbackCategory, 'ar'));
            $this->assertNull(NotificationTemplateService::categoryFieldLabel($fallbackCategory, 'en'));

            $arFallback = $templates->fieldJobAlert('منسق عمليات', $fallbackCategory, null, null, 'ar');
            $enFallback = $templates->fieldJobAlert('Operations Coordinator', $fallbackCategory, null, null, 'en');

            $this->assertSame('وظيفة جديدة مناسبة لك', $arFallback['title']);
            $this->assertSame('منسق عمليات', $arFallback['body']);
            $this->assertSame('New job for you', $enFallback['title']);
            $this->assertSame('Operations Coordinator', $enFallback['body']);
        }
    }

    public function test_healthcare_user_receives_arabic_field_alert_for_different_medical_title_while_engineering_user_does_not(): void
    {
        Queue::fake();

        $dentistTitle = JobTitle::query()->create([
            'slug' => 'dentist',
            'name_ar' => 'طبيب أسنان',
            'name_en' => 'Dentist',
            'category' => 'healthcare',
            'keywords' => ['dentist', 'dental', 'أسنان', 'طب الأسنان'],
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $nurseTitle = JobTitle::query()->create([
            'slug' => 'icu-nurse',
            'name_ar' => 'ممرض عناية مركزة',
            'name_en' => 'ICU Nurse',
            'category' => 'healthcare',
            'keywords' => ['nurse', 'icu', 'تمريض', 'عناية مركزة'],
            'is_active' => true,
            'sort_order' => 2,
        ]);

        $civilEngineerTitle = JobTitle::query()->create([
            'slug' => 'civil-engineer',
            'name_ar' => 'مهندس مدني',
            'name_en' => 'Civil Engineer',
            'category' => 'engineering',
            'keywords' => ['civil', 'autocad', 'structural', 'مهندس مدني', 'إنشاءات'],
            'is_active' => true,
            'sort_order' => 3,
        ]);

        $healthcareUser = $this->verifiedUserWithToken(['job_title_id' => $dentistTitle->id]);
        $this->configureOpenPreference($healthcareUser, ['language' => 'ar']);

        $engineeringUser = $this->verifiedUserWithToken(['job_title_id' => $civilEngineerTitle->id]);
        $this->configureOpenPreference($engineeringUser, ['language' => 'ar']);

        $healthcareJob = JobNews::query()->create([
            'language' => 'ar',
            'title' => 'أخصائي تمريض طوارئ',
            'company' => 'مستشفى الملك فيصل التخصصي',
            'body' => 'مطلوب أخصائي تمريض طوارئ بخبرة سريرية وتصنيف الهيئة السعودية للتخصصات الصحية.',
            'job_title_id' => $nurseTitle->id,
            'category' => 'healthcare',
            'location' => 'الرياض',
            'city' => 'riyadh',
            'is_published' => true,
            'published_at' => now(),
        ]);

        $scorer = app(SmartJobMatchScorer::class);
        $hcScore = $scorer->score($healthcareUser, $healthcareJob);
        $engScore = $scorer->score($engineeringUser, $healthcareJob);

        $this->assertTrue($hcScore['category_match']);
        $this->assertGreaterThanOrEqual(75, $hcScore['match_percent']);
        $this->assertFalse($engScore['category_match']);
        $this->assertSame(0, $engScore['match_percent']);

        $now = Carbon::parse('2026-07-17 13:00:00', 'UTC');
        $result = app(SmartJobAlertService::class)->notifyForJob($healthcareJob, $now);

        $this->assertSame(1, $result['sent']);
        Queue::assertPushed(SendPushNotificationJob::class, 1);
        Queue::assertPushed(SendPushNotificationJob::class, function (SendPushNotificationJob $pushed) use ($healthcareUser, $healthcareJob): bool {
            return $pushed->userId === $healthcareUser->id
                && $pushed->title === 'وظيفة جديدة في المجال الطبي'
                && str_contains($pushed->body, 'أخصائي تمريض طوارئ')
                && str_contains($pushed->body, 'مستشفى الملك فيصل التخصصي')
                && ($pushed->data['category'] ?? null) === 'healthcare'
                && ($pushed->data['job_id'] ?? null) === (string) $healthcareJob->id;
        });
        Queue::assertNotPushed(SendPushNotificationJob::class, fn (SendPushNotificationJob $pushed) => $pushed->userId === $engineeringUser->id);

        $decision = NotificationDecision::query()->where('user_id', $healthcareUser->id)->firstOrFail();
        $this->assertSame('healthcare', $decision->context['category'] ?? null);
    }

    public function test_engineering_user_receives_engineering_field_alert_while_healthcare_user_does_not(): void
    {
        Queue::fake();

        $mechanicalTitle = JobTitle::query()->create([
            'slug' => 'mechanical-engineer',
            'name_ar' => 'مهندس ميكانيكي',
            'name_en' => 'Mechanical Engineer',
            'category' => 'engineering',
            'keywords' => ['mechanical', 'hvac', 'solidworks', 'ميكانيكي'],
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $electricalTitle = JobTitle::query()->create([
            'slug' => 'electrical-engineer',
            'name_ar' => 'مهندس كهربائي',
            'name_en' => 'Electrical Engineer',
            'category' => 'engineering',
            'keywords' => ['electrical', 'substation', 'plc', 'كهربائي'],
            'is_active' => true,
            'sort_order' => 2,
        ]);

        $doctorTitle = JobTitle::query()->create([
            'slug' => 'general-physician',
            'name_ar' => 'طبيب عام',
            'name_en' => 'General Physician',
            'category' => 'healthcare',
            'keywords' => ['physician', 'doctor', 'clinic', 'طبيب عام'],
            'is_active' => true,
            'sort_order' => 3,
        ]);

        $engineeringUser = $this->verifiedUserWithToken(['job_title_id' => $mechanicalTitle->id]);
        $this->configureOpenPreference($engineeringUser, ['language' => 'ar']);

        $healthcareUser = $this->verifiedUserWithToken(['job_title_id' => $doctorTitle->id]);
        $this->configureOpenPreference($healthcareUser, ['language' => 'ar']);

        $engineeringJob = JobNews::query()->create([
            'language' => 'ar',
            'title' => 'مهندس كهرباء محطات تحويل',
            'company' => 'الشركة السعودية للكهرباء',
            'body' => 'الإشراف على أنظمة الجهد العالي ومحطات التحويل الكهربائية.',
            'job_title_id' => $electricalTitle->id,
            'category' => 'engineering',
            'location' => 'الدمام',
            'city' => 'dammam',
            'is_published' => true,
            'published_at' => now(),
        ]);

        $now = Carbon::parse('2026-07-17 13:00:00', 'UTC');
        $result = app(SmartJobAlertService::class)->notifyForJob($engineeringJob, $now);

        $this->assertSame(1, $result['sent']);
        Queue::assertPushed(SendPushNotificationJob::class, 1);
        Queue::assertPushed(SendPushNotificationJob::class, function (SendPushNotificationJob $pushed) use ($engineeringUser): bool {
            return $pushed->userId === $engineeringUser->id
                && $pushed->title === 'وظيفة جديدة في المجال الهندسي'
                && str_contains($pushed->body, 'مهندس كهرباء محطات تحويل')
                && ($pushed->data['category'] ?? null) === 'engineering';
        });
        Queue::assertNotPushed(SendPushNotificationJob::class, fn (SendPushNotificationJob $pushed) => $pushed->userId === $healthcareUser->id);
    }

    public function test_english_preference_user_receives_english_field_alert_and_end_to_end_push(): void
    {
        Queue::fake();

        $doctorTitle = JobTitle::query()->create([
            'slug' => 'cardiologist',
            'name_ar' => 'طبيب قلب',
            'name_en' => 'Cardiologist',
            'category' => 'healthcare',
            'keywords' => ['cardiology', 'cardiologist', 'ecg'],
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $user = $this->verifiedUserWithToken(['job_title_id' => $doctorTitle->id]);
        $this->configureOpenPreference($user, ['language' => 'en']);

        $job = JobNews::query()->create([
            'language' => 'en',
            'title' => 'Clinical Radiologist',
            'company' => 'King Saud Medical City',
            'body' => 'Diagnostic imaging and radiology reporting in Riyadh.',
            'category' => 'healthcare',
            'location' => 'Riyadh',
            'city' => 'riyadh',
            'is_published' => true,
            'published_at' => now(),
        ]);

        $now = Carbon::parse('2026-07-17 13:00:00', 'UTC');
        $result = app(SmartJobAlertService::class)->notifyForJob($job, $now);

        $this->assertSame(1, $result['sent']);

        $pushedJob = null;
        Queue::assertPushed(SendPushNotificationJob::class, function (SendPushNotificationJob $pushed) use ($user, &$pushedJob): bool {
            if ($pushed->userId !== $user->id) {
                return false;
            }
            $pushedJob = $pushed;

            return $pushed->title === 'New job in Healthcare'
                && str_contains($pushed->body, 'Clinical Radiologist')
                && str_contains($pushed->body, 'King Saud Medical City')
                && ($pushed->data['category'] ?? null) === 'healthcare';
        });

        $this->assertNotNull($pushedJob);

        // Verify SendPushNotificationJob::handle() preserves the localized field title & body.
        $sent = [];
        $firebase = Mockery::mock(FirebaseNotificationService::class)->makePartial();
        $firebase->shouldReceive('sendToTokens')->once()->andReturnUsing(function ($tokens, $title, $body) use (&$sent) {
            $sent = [$title, $body];

            return ['successes' => 1];
        });

        $pushedJob->handle($firebase);
        $this->assertSame('New job in Healthcare', $sent[0]);
        $this->assertStringContainsString('Clinical Radiologist', $sent[1]);
    }

    public function test_duplicate_field_job_notification_prevention_holds(): void
    {
        Queue::fake();

        $doctorTitle = JobTitle::query()->create([
            'slug' => 'pediatrician',
            'name_ar' => 'طبيب أطفال',
            'name_en' => 'Pediatrician',
            'category' => 'healthcare',
            'keywords' => ['pediatrics', 'child', 'أطفال'],
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $user = $this->verifiedUserWithToken(['job_title_id' => $doctorTitle->id]);
        $this->configureOpenPreference($user, ['language' => 'ar']);

        $job = JobNews::query()->create([
            'language' => 'ar',
            'title' => 'أخصائي مختبرات طبية',
            'company' => 'مجمع الملك الطبي',
            'body' => 'فحوصات مخبرية طبية وتحاليل دم.',
            'category' => 'healthcare',
            'is_published' => true,
            'published_at' => now(),
        ]);

        $now = Carbon::parse('2026-07-17 13:00:00', 'UTC');
        $service = app(SmartJobAlertService::class);

        $first = $service->notifyForJob($job, $now);
        $this->assertSame(1, $first['sent']);
        Queue::assertPushed(SendPushNotificationJob::class, 1);

        // Second attempt 48 hours later with a fresh service instance must still be skipped.
        app()->forgetInstance(SmartJobAlertService::class);
        $second = app(SmartJobAlertService::class)->notifyForJob($job, $now->copy()->addHours(48));
        $this->assertSame(0, $second['sent']);
        Queue::assertPushed(SendPushNotificationJob::class, 1);
    }

    private function verifiedUserWithToken(array $overrides = []): User
    {
        $user = User::factory()->create(array_merge([
            'email_verified_at' => now(),
        ], $overrides));

        UserFcmToken::query()->create([
            'user_id' => $user->id,
            'token' => 'fcm-'.Str::random(16),
            'platform' => 'android',
            'is_active' => true,
            'last_seen_at' => now(),
        ]);

        return $user->fresh();
    }

    private function configureOpenPreference(User $user, array $overrides = []): void
    {
        $pref = app(NotificationPreferenceService::class)->forUser($user);
        $pref->forceFill(array_merge([
            'enabled' => true,
            'language' => 'ar',
            'timezone_offset_minutes' => 0,
            'preferred_time' => '12:00',
            'quiet_hours_start' => '01:00',
            'quiet_hours_end' => '02:00',
            'max_per_week' => 4,
            'last_active_at' => now()->subDays(2),
        ], $overrides))->save();
    }
}
