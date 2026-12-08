<?php

namespace Tests\Feature;

use App\Models\JobNews;
use App\Services\Jobs\JobPostClassifier;
use App\Services\Jobs\JobTaxonomyMatcher;
use App\Services\Jobs\SaudiJobAggregatorService;
use App\Services\JobsImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

class JobTitleQualityInvariantTest extends TestCase
{
    use RefreshDatabase;

    public function test_date_like_strings_across_arabic_english_hijri_gregorian_and_serials_are_rejected(): void
    {
        $invalidTitles = [
            '2026-12-08',
            '08/12/2026',
            '1447/05/12',
            '١٤٤٧/٠٥/١٢ هـ',
            'الأحد 8 ديسمبر 2026',
            'الخميس ١٥ رمضان ١٤٤٧ هـ',
            'تاريخ النشر: 2026-11-01',
            'الموافق 12 ذو القعدة 1447',
            'Sunday, December 8, 2026',
            'Mon, 8 Dec 2026 14:30',
            'Posted: Jan 15, 2026',
            '46364', // Excel serial date number
            '   ',
            '12/2026',
        ];

        foreach ($invalidTitles as $candidate) {
            $this->assertFalse(
                JobPostClassifier::isValidTitleText($candidate),
                "Expected date/numeric string to be rejected as a job title: [{$candidate}]"
            );
        }
    }

    public function test_clear_job_titles_including_those_mentioning_a_year_remain_valid(): void
    {
        $validTitles = [
            'مهندس برمجيات',
            'محاسب عام - الرياض',
            'مدير مشاريع تقنية المعلومات 2026',
            'Senior Backend Engineer (Laravel)',
            '2026 Graduate Development Program',
            'CFO',
            'مطور تطبيقات Flutter',
            'أخصائي موارد بشرية',
        ];

        foreach ($validTitles as $candidate) {
            $this->assertTrue(
                JobPostClassifier::isValidTitleText($candidate),
                "Expected valid job title to be accepted: [{$candidate}]"
            );
        }
    }

    public function test_title_from_skips_leading_date_lines_and_extracts_clear_role_title(): void
    {
        $classifier = new JobPostClassifier(new JobTaxonomyMatcher());

        $postWithArabicDateHeader = implode("\n", [
            'الأحد 8 ديسمبر 2026',
            '1447/06/18 هـ',
            'مهندس برمجيات أول - الرياض',
            'التقديم عبر الرابط: https://example.com/apply',
        ]);

        $this->assertSame('مهندس برمجيات أول - الرياض', $classifier->titleFrom($postWithArabicDateHeader));

        $postWithOnlyDates = implode("\n", [
            '2026-12-08',
            'الأحد 8 ديسمبر 2026',
            '1447/06/18',
        ]);

        $this->assertSame('', $classifier->titleFrom($postWithOnlyDates));
    }

    public function test_importer_rejects_rows_whose_title_is_a_date_or_excel_serial_number(): void
    {
        $importer = app(JobsImportService::class);
        $csv = implode("\n", [
            'language,title,body',
            'ar,46364,تفاصيل الوظيفة الكاملة في الرياض.',
            'ar,الأحد 8 ديسمبر 2026,تفاصيل الوظيفة الكاملة في جدة.',
            'ar,محلل بيانات - الدمام,مطلوب محلل بيانات بخبرة سنتين.',
        ]);
        $result = $importer->importCsvString($csv, JobsImportService::SOURCE_SHEET);

        $this->assertSame(1, $result['created']);
        $this->assertSame(2, $result['skipped']);
        $this->assertSame(1, JobNews::count());
        $this->assertDatabaseHas('job_news', ['title' => 'محلل بيانات - الدمام']);
    }

    public function test_aggregator_rejects_new_date_title_and_preserves_valid_title_on_refetch(): void
    {
        $aggregator = app(SaudiJobAggregatorService::class);
        $persist = new ReflectionMethod($aggregator, 'persistAggregatedJob');
        $persist->setAccessible(true);

        // Brand-new job with date-only title is rejected
        $status = $persist->invoke($aggregator, [
            'language' => 'ar',
            'title' => '2026-12-08',
            'company' => 'شركة اختبار',
            'location' => 'الرياض',
            'body' => 'تفاصيل الوظيفة',
            'url' => 'https://example.com/job/1',
            'apply_url' => 'https://example.com/job/1',
            'apply_email' => null,
            'published_at' => now(),
            'valid_from' => now()->toDateString(),
            'valid_until' => now()->addDays(14)->toDateString(),
            'is_published' => true,
            'source' => 'direct',
            'external_source' => 'test_feed',
            'external_id' => 'ext-date-1',
            'job_title_id' => null,
            'category' => null,
            'city' => 'الرياض',
            'is_remote' => false,
        ]);

        $this->assertSame('rejected', $status);
        $this->assertSame(0, JobNews::count());

        // Existing valid job keeps its clean title if a refetch sends a date title
        $createdStatus = $persist->invoke($aggregator, [
            'language' => 'ar',
            'title' => 'مهندس شبكات - الخبر',
            'company' => 'شركة اختبار',
            'location' => 'الخبر',
            'body' => 'مطلوب مهندس شبكات.',
            'url' => 'https://example.com/job/2',
            'apply_url' => 'https://example.com/job/2',
            'apply_email' => null,
            'published_at' => now(),
            'valid_from' => now()->toDateString(),
            'valid_until' => now()->addDays(14)->toDateString(),
            'is_published' => true,
            'source' => 'direct',
            'external_source' => 'test_feed',
            'external_id' => 'ext-valid-2',
            'job_title_id' => null,
            'category' => null,
            'city' => 'الخبر',
            'is_remote' => false,
        ]);
        $this->assertSame('created', $createdStatus);

        $updatedStatus = $persist->invoke($aggregator, [
            'language' => 'ar',
            'title' => 'الأحد 8 ديسمبر 2026',
            'company' => 'شركة اختبار',
            'location' => 'الخبر',
            'body' => 'مطلوب مهندس شبكات (تحديث).',
            'url' => 'https://example.com/job/2',
            'apply_url' => 'https://example.com/job/2',
            'apply_email' => null,
            'published_at' => now(),
            'valid_from' => now()->toDateString(),
            'valid_until' => now()->addDays(14)->toDateString(),
            'is_published' => true,
            'source' => 'direct',
            'external_source' => 'test_feed',
            'external_id' => 'ext-valid-2',
            'job_title_id' => null,
            'category' => null,
            'city' => 'الخبر',
            'is_remote' => false,
        ]);
        $this->assertSame('updated', $updatedStatus);
        $this->assertSame('مهندس شبكات - الخبر', JobNews::where('external_id', 'ext-valid-2')->value('title'));
    }
}
