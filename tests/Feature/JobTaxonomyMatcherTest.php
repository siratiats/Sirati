<?php

namespace Tests\Feature;

use App\Models\JobTitle;
use App\Services\AtsScoringService;
use App\Services\Jobs\JobTaxonomyMatcher;
use Database\Seeders\JobTitleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Production callers: SaudiJobAggregatorService and JobNewsSeeder (job_news.job_title_id/category),
// which JobProfileMatcherService compares with the user's job title.
class JobTaxonomyMatcherTest extends TestCase
{
    use RefreshDatabase;

    private JobTaxonomyMatcher $matcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(JobTitleSeeder::class);
        $this->matcher = app(JobTaxonomyMatcher::class);
    }

    /** @return iterable<JobTitle> */
    private function titles(): iterable
    {
        return JobTitle::query()->where('slug', '!=', 'other')->get();
    }

    public function test_every_title_name_resolves_to_itself_in_both_languages_and_with_noise(): void
    {
        foreach ($this->titles() as $title) {
            $postings = [
                $title->name_en,
                mb_strtoupper($title->name_en),
                $title->name_ar,
                'Senior '.$title->name_en,
                $title->name_en.' - Riyadh',
                'مطلوب '.$title->name_ar,
                $title->name_ar.' - جدة',
            ];

            foreach ($postings as $posting) {
                $resolved = $this->matcher->resolveJobTitle($posting);
                $this->assertSame(
                    $title->slug,
                    $resolved?->slug,
                    "Posting [{$posting}] resolved to [".($resolved?->slug ?? 'null').'].',
                );
            }
        }
    }

    public function test_other_is_never_matched_automatically(): void
    {
        $postings = ['Other', 'أخرى', 'Physiotherapist', 'Mother and child nurse', 'Other duties as assigned'];
        foreach ($this->titles() as $title) {
            $postings[] = $title->name_en.' and other duties';
        }

        foreach ($postings as $posting) {
            $this->assertNotSame('other', $this->matcher->resolveJobTitle($posting, 'other tasks')?->slug, $posting);
        }
    }

    public function test_keywords_only_match_whole_words(): void
    {
        foreach ($this->titles() as $title) {
            foreach ($title->keywords ?? [] as $keyword) {
                if (! preg_match('/^[a-z]+$/', $keyword)) {
                    continue;
                }
                // The keyword buried inside one longer word must not count.
                $posting = 'zq'.$keyword.'qz';
                $this->assertNull(
                    $this->matcher->resolveJobTitle($posting, 'prefix'.$keyword.'suffix'),
                    "Keyword [{$keyword}] matched inside [{$posting}].",
                );
            }
        }
    }

    public function test_category_is_always_a_scorer_category(): void
    {
        $keys = array_keys(AtsScoringService::jobKeywords());
        $postings = ['Geotechnical consultant', 'Barista', 'مستشار لوجستي', 'Cloud Architect', 'xyz'];
        foreach ($this->titles() as $title) {
            $postings[] = $title->name_en;
            $postings[] = $title->name_ar;
        }

        foreach ($postings as $posting) {
            $match = $this->matcher->match($posting, '', 'الرياض');
            $this->assertContains($match['category'], $keys, "Posting [{$posting}] got [{$match['category']}].");
            if ($match['job_title_id'] === null) {
                $this->assertSame(AtsScoringService::inferCategory($posting), $match['category']);
            }
        }
    }

    public function test_unknown_posting_falls_back_to_the_category_the_scorer_infers(): void
    {
        foreach ([
            'Senior Geotechnical Engineer (Civil)' => 'engineering',
            'Hospital Nurse Educator' => 'healthcare',
            'Pharmaceutical Warehouse Lead' => 'pharmacy',
            'Kotlin Developer' => 'software',
        ] as $posting => $expected) {
            $match = $this->matcher->match($posting);
            if ($match['job_title_id'] === null) {
                $this->assertSame($expected, $match['category'], $posting);
            } else {
                $this->assertSame($expected, JobTitle::find($match['job_title_id'])->category, $posting);
            }
        }
    }

    public function test_vision_2030_expanded_roles_match_accurately_across_all_sectors(): void
    {
        $cases = [
            ['title' => 'Senior Legal Counsel - Riyadh', 'body' => 'Corporate law and arbitration', 'slug' => 'legal-counsel', 'category' => 'legal'],
            ['title' => 'أخصائي حوكمة وامتثال - الرياض', 'body' => 'SAMA compliance and GRC', 'slug' => 'grc-compliance-specialist', 'category' => 'legal'],
            ['title' => 'Supply Chain Manager - NEOM', 'body' => 'Demand planning and S&OP', 'slug' => 'supply-chain-manager', 'category' => 'supply_chain'],
            ['title' => 'مخلّص جمركي - ميناء جدة', 'body' => 'منصة فسح وتخليص جمركي', 'slug' => 'customs-clearance-specialist', 'category' => 'supply_chain'],
            ['title' => 'Hotel Manager - Red Sea Global', 'body' => 'Hotel operations and guest satisfaction', 'slug' => 'hotel-manager', 'category' => 'hospitality'],
            ['title' => 'منسق علاقات حكومية (GRO)', 'body' => 'إدارة منصات قوى ومقيم والتأمينات', 'slug' => 'government-relations-officer', 'category' => 'administration'],
            ['title' => 'Instructional Designer', 'body' => 'Articulate Storyline and LMS', 'slug' => 'instructional-designer', 'category' => 'education'],
            ['title' => 'مصمم موشن جرافيك', 'body' => 'After Effects and 2D animation', 'slug' => 'motion-graphics-designer', 'category' => 'creative'],
            ['title' => 'AML & Fraud Specialist - Banking', 'body' => 'KYC and transaction monitoring', 'slug' => 'aml-fraud-specialist', 'category' => 'finance'],
            ['title' => 'Senior Flutter Developer', 'body' => 'Dart, Riverpod, BLoC mobile apps', 'slug' => 'flutter-developer', 'category' => 'software'],
        ];

        foreach ($cases as $case) {
            $match = $this->matcher->match($case['title'], $case['body']);
            $resolved = $match['job_title_id'] !== null ? JobTitle::find($match['job_title_id']) : null;

            $this->assertSame($case['slug'], $resolved?->slug, "Posting [{$case['title']}] resolved to [".($resolved?->slug ?? 'null').'].');
            $this->assertSame($case['category'], $match['category'], "Posting [{$case['title']}] category mismatch.");
        }
    }
}
