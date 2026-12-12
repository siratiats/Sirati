<?php

namespace Tests\Feature;

use App\Contracts\CvAiProvider;
use App\Enums\AiStatus;
use App\Jobs\GenerateCvContentJob;
use App\Models\CvAnalysis;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Services\Ats\ScoreInput;
use App\Services\AtsScoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AtsScoringRegressionTest extends TestCase
{
    use RefreshDatabase;

    private AtsScoringService $scorer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->scorer = app(AtsScoringService::class);
    }

    public function test_scorer_version_migration_is_idempotent_and_columns_exist(): void
    {
        $this->assertTrue(Schema::hasColumn('cv_analyses', 'scorer_version'));
        $this->assertTrue(Schema::hasColumn('generated_cvs', 'scorer_version'));

        $migration = require database_path('migrations/2026_12_12_000001_add_scorer_version_to_cv_tables.php');
        $migration->up();

        $this->assertTrue(Schema::hasColumn('cv_analyses', 'scorer_version'));
        $this->assertTrue(Schema::hasColumn('generated_cvs', 'scorer_version'));
    }

    public function test_sync_generated_cv_and_rescan_analysis_are_path_independent(): void
    {
        $aiMarkdownWithIdentity = <<<'MD'
# Layla Al-Qahtani
Senior Laravel Backend Engineer
layla.qahtani@example.com | +966 55 432 1098 | linkedin.com/in/layla-qahtani | Riyadh

## Professional Summary
Senior Laravel Backend Engineer with 6 years of experience building scalable REST APIs and microservices. Proven track record in PostgreSQL optimization, Redis caching, and automated CI/CD pipelines across fintech teams.

## Skills
PHP, Laravel, PostgreSQL, Redis, Docker, Kubernetes, REST API, Git, Agile, Scrum

## Experience
Senior Backend Engineer, FinCore Technologies, 2021 - 2025
- Developed Laravel REST APIs serving 120,000 active customers with 99.95% uptime.
- Optimized PostgreSQL queries and Redis caching, reducing API p95 latency by 45%.
- Automated Docker and Kubernetes deployments, cutting release cycle time by 60%.
- Led a backend squad of 5 engineers delivering 18 quarterly roadmap milestones.

Backend Developer, CloudBridge Solutions, 2019 - 2021
- Built payment reconciliation services processing 40,000 daily transactions.
- Improved test coverage by 35% and reduced production incidents by 30%.

## Education
Bachelor of Computer Science, King Saud University, 2019

## Certifications
AWS Certified Developer Associate
MD;

        $this->app->instance(CvAiProvider::class, $this->fakeConfiguredProvider($aiMarkdownWithIdentity));

        $user = User::factory()->create();
        $jobDescription = 'Looking for a Senior Laravel Backend Engineer skilled in PHP, Laravel, PostgreSQL, Redis, Docker, and Kubernetes for distributed APIs.';

        $genResponse = $this->actingAs($user, 'sanctum')->postJson('/api/generated-cvs', [
            'full_name' => 'Layla Al-Qahtani',
            'email' => 'layla.qahtani@example.com',
            'phone' => '+966 55 432 1098',
            'linkedin' => 'linkedin.com/in/layla-qahtani',
            'location' => 'Riyadh',
            'target_job_title' => 'Senior Laravel Backend Engineer',
            'job_description_input' => $jobDescription,
            'language' => 'en',
            'summary_input' => 'Senior Laravel Backend Engineer with 6 years of experience.',
            'skills_input' => 'PHP, Laravel, PostgreSQL, Redis, Docker, Kubernetes',
            'experience_input' => 'Senior Backend Engineer at FinCore Technologies (2021 - 2025). Developed Laravel REST APIs serving 120,000 active customers and optimized PostgreSQL queries.',
            'education_input' => 'Bachelor of Computer Science, King Saud University, 2019',
            'certifications_input' => 'AWS Certified Developer Associate',
        ]);

        $genResponse->assertCreated();
        $generatedCv = GeneratedCv::findOrFail($genResponse->json('data.id'));

        // Stored generated_markdown still strips the duplicate identity header
        $this->assertStringNotContainsString('layla.qahtani@example.com', $generatedCv->generated_markdown);
        $this->assertSame(AtsScoringService::SCORER_VERSION, $generatedCv->scorer_version);
        // Contact score must be full 5/5 because scoring included the identity header
        $this->assertSame(5, $generatedCv->criteria['contact']['score']);

        // Re-scan the full exported text (identity header + stored markdown) via CvAnalysisController
        $fullText = ScoreInput::composeWithIdentityHeader(
            bodyMarkdown: $generatedCv->generated_markdown,
            fullName: $generatedCv->full_name,
            headline: $generatedCv->target_job_title,
            email: $generatedCv->email,
            phone: $generatedCv->phone,
            linkedin: $generatedCv->linkedin,
            location: $generatedCv->location,
        );

        $analysisResponse = $this->actingAs($user, 'sanctum')->postJson('/api/cv-analyses', [
            'target_job_title' => $generatedCv->target_job_title,
            'job_description' => $jobDescription,
            'resume_text' => $fullText,
        ]);

        $analysisResponse->assertCreated();
        $analysis = CvAnalysis::findOrFail($analysisResponse->json('data.id'));

        $this->assertSame(AtsScoringService::SCORER_VERSION, $analysis->scorer_version);
        $this->assertSame($generatedCv->score_total, $analysis->score_total, 'GeneratedCv score_total must equal re-scanned CvAnalysis score_total (±0).');
        $this->assertSame($generatedCv->grade, $analysis->grade);
        $this->assertSame($generatedCv->criteria, $analysis->criteria);
    }

    public function test_async_generate_cv_content_job_matches_rescan_and_score_document_contract(): void
    {
        $aiMarkdown = <<<'MD'
# Omar Al-Harbi
Clinical Pharmacist
omar.harbi@example.com | +966 50 987 6543 | linkedin.com/in/omar-harbi | Jeddah

## Professional Summary
Licensed Clinical Pharmacist with 5 years of hospital pharmacy experience in medication therapy management and drug interaction review. Dedicated to patient safety, SFDA compliance, and multidisciplinary clinical rounds.

## Skills
Clinical Pharmacy, Dispensing, Drug Interactions, Patient Counseling, SFDA, Formulary, Pharmacovigilance

## Experience
Clinical Pharmacist, King Abdulaziz Medical City, 2020 - 2025
- Reviewed 150+ inpatient prescriptions daily, preventing 40% of potential drug interactions.
- Implemented formulary optimization protocols that reduced medication waste by 22%.
- Counseled 600+ patients on discharge therapy plans, improving adherence by 18%.

## Education
Doctor of Pharmacy (PharmD), King Abdulaziz University, 2020

## Certifications
SCFHS Licensed Pharmacist
MD;

        $user = User::factory()->create();
        $jobDescription = 'Seeking a Clinical Pharmacist experienced in drug interactions, formulary management, patient counseling, and SFDA pharmacovigilance.';

        $generatedCv = GeneratedCv::create([
            'user_id' => $user->id,
            'full_name' => 'Omar Al-Harbi',
            'email' => 'omar.harbi@example.com',
            'phone' => '+966 50 987 6543',
            'linkedin' => 'linkedin.com/in/omar-harbi',
            'location' => 'Jeddah',
            'target_job_title' => 'Clinical Pharmacist',
            'job_description_input' => $jobDescription,
            'language' => 'en',
            'summary_input' => 'Clinical Pharmacist',
            'skills_input' => 'Clinical Pharmacy, SFDA',
            'experience_input' => 'Hospital pharmacist 2020 - 2025',
            'education_input' => 'PharmD, 2020',
            'generated_markdown' => '## Summary',
            'form_payload' => [
                'full_name' => 'Omar Al-Harbi',
                'email' => 'omar.harbi@example.com',
                'phone' => '+966 50 987 6543',
                'linkedin' => 'linkedin.com/in/omar-harbi',
                'location' => 'Jeddah',
                'target_job_title' => 'Clinical Pharmacist',
                'job_description_input' => $jobDescription,
                'language' => 'en',
            ],
            'ai_status' => AiStatus::Queued,
            'score_total' => 0,
            'grade' => 'F',
            'criteria' => [],
        ]);

        $job = new GenerateCvContentJob($generatedCv->id, $generatedCv->updated_at?->toISOString());
        $job->handle($this->fakeConfiguredProvider($aiMarkdown), $this->scorer);

        $generatedCv->refresh();

        $this->assertSame(AiStatus::Completed, $generatedCv->ai_status);
        $this->assertSame(AtsScoringService::SCORER_VERSION, $generatedCv->scorer_version);
        $this->assertSame(5, $generatedCv->criteria['contact']['score']);
        $this->assertStringNotContainsString('omar.harbi@example.com', $generatedCv->generated_markdown);

        // Re-score via ScoreInput directly (exact same path CvAnalysisController uses)
        $rescanText = ScoreInput::composeWithIdentityHeader(
            bodyMarkdown: $generatedCv->generated_markdown,
            fullName: $generatedCv->full_name,
            headline: $generatedCv->target_job_title,
            email: $generatedCv->email,
            phone: $generatedCv->phone,
            linkedin: $generatedCv->linkedin,
            location: $generatedCv->location,
        );
        $rescanScore = $this->scorer->scoreInput(new ScoreInput(
            resumeText: $rescanText,
            targetJobTitle: $generatedCv->target_job_title,
            jobDescription: $jobDescription,
        ));

        $this->assertSame($rescanScore['total'], $generatedCv->score_total);
        $this->assertSame($rescanScore['grade'], $generatedCv->grade);
        $this->assertSame($rescanScore['criteria'], $generatedCv->criteria);

        // scoreDocument() uses the same ScoreInput::fromCvDocument representation
        $docScore = $this->scorer->scoreDocument($generatedCv->cvDocument(), null, $jobDescription);
        $this->assertSame(AtsScoringService::SCORER_VERSION, $docScore['scorer_version']);
        $this->assertSame(5, $docScore['criteria']['contact']['score']);
        $this->assertSame('job_description', $docScore['keyword_source']);
    }

    public function test_has_phone_rejects_arbitrary_year_ranges_and_accepts_valid_phones(): void
    {
        $yearRanges = [
            '2018-2019',
            '2020 - 2024',
            '1998–2002',
            '2015 — 2021',
            '2019/2023',
            '(2017-2020)',
            '1995 - 1999',
        ];

        foreach ($yearRanges as $range) {
            $cvWithoutPhone = <<<CV
Noura Al-Mutairi
Operations Analyst
noura@example.com

Summary
Operations analyst with strong experience in reporting, planning, and cross-functional workflow improvements across regional teams.

Experience
Operations Analyst, Gulf Corp, {$range}
- Improved order processing efficiency by 28% across 15 branches during {$range}.
- Reduced fulfillment errors by 35% through standardized QA checklists.
- Managed 40+ vendor accounts with 98% on-time delivery.

Education
Bachelor of Business Administration, 2017
CV;

            $result = $this->scorer->score($cvWithoutPhone, 'Operations Analyst');
            // Email only = 2 points (no phone, no linkedin)
            $this->assertSame(
                2,
                $result['criteria']['contact']['score'],
                "Year range '{$range}' must NOT be matched as a phone number.",
            );
            // The line containing the year range + 28% must NOT be skipped by countQuantifiedAchievements
            $this->assertGreaterThanOrEqual(
                14,
                $result['criteria']['experience']['score'],
                "Experience line containing year range '{$range}' and a metric must still count as quantified.",
            );
        }

        $validPhones = [
            '+966 55 123 4567',
            '+966501234567',
            '0551234567',
            '055-123-4567',
            '00966541234567',
            '+1 (415) 555-2671',
            '+44 20 7946 0958',
            '(555) 123-4567',
            '+971 50 987 6543',
        ];

        foreach ($validPhones as $phone) {
            $cvWithPhone = <<<CV
Noura Al-Mutairi
Operations Analyst
noura@example.com | {$phone}

Summary
Operations analyst with strong experience in reporting, planning, and cross-functional workflow improvements.

Experience
Operations Analyst, Gulf Corp, 2020 - 2024
- Improved order processing efficiency by 28%.

Education
Bachelor of Business Administration, 2019
CV;

            $result = $this->scorer->score($cvWithPhone, 'Operations Analyst');
            // Email (2) + Phone (1) = 3
            $this->assertSame(
                3,
                $result['criteria']['contact']['score'],
                "Valid phone '{$phone}' must be recognized.",
            );
        }

        // Overlong numeric IDs and short postal/PO numbers must not match
        $nonPhones = ['PO Box 31952, Postal 34423', 'Ref ID 123456789012345678', 'Ext 1234567'];
        foreach ($nonPhones as $noise) {
            $cv = "Test User\ntest@example.com | {$noise}\n\nSummary\nClean summary text for testing contact detection.\n\nExperience\nRole 2021 - 2024\n- Improved speed by 20%.";
            $result = $this->scorer->score($cv, 'Analyst');
            $this->assertSame(2, $result['criteria']['contact']['score'], "Non-phone '{$noise}' must not match as phone.");
        }
    }

    public function test_summary_anti_stuffing_accepts_clean_prose_and_rejects_keyword_dumps(): void
    {
        $cleanSummaries = [
            // Exact boundary case: 2 sentences, 33 words, 4 occurrences of "and" (4/33 = 0.1212 > 0.12)
            'Results-driven software engineer with strong experience in backend design and API architecture across cloud and fintech systems. Proven ability to mentor junior developers and streamline release workflows while improving reliability and performance.',
            // 3 sentences with 5 natural "and"s
            'Dedicated project manager with 7 years leading infrastructure and digital transformation programs. Skilled in budgeting, vendor negotiations, and executive reporting for public and private sector clients. Focused on operational excellence and timely delivery.',
            // Prose with an inline comma-separated tech stack
            'Senior platform engineer with 6 years of experience building resilient distributed systems. Proficient in PHP, Laravel, PostgreSQL, Redis, Docker, Kubernetes, and Terraform for high-throughput financial services.',
            // Clean Arabic multi-sentence summary with natural conjunctions
            'مهندس برمجيات أول بخبرة 6 سنوات في تصميم وتطوير الأنظمة السحابية وواجهات برمجة التطبيقات عالية الأداء. أركز على جودة الكود وتحسين الأداء وتعاون الفرق الهندسية لتحقيق أهداف المنتج.',
        ];

        foreach ($cleanSummaries as $index => $summary) {
            $cv = $this->buildCvWithSummary($summary);
            $result = $this->scorer->score($cv, 'Software Engineer');

            $this->assertSame(
                5,
                $result['criteria']['summary']['score'],
                "Clean prose summary #{$index} must earn full 5/5 summary score.",
            );
        }

        $stuffedSummaries = [
            // Run-on conjunction chain (SIRATI-87)
            'I worked at a company from 2019 to 2025 and did marketing and campaign and brand and content and social media and seo and sem and ppc and google ads and meta ads and analytics.',
            // Bare conjunction keyword list
            'PHP and Laravel and SQL and Git and Docker and AWS and Redis and Kubernetes and Agile and Scrum',
            // Bare comma-separated keyword dump masquerading as summary
            'PHP, Laravel, SQL, Git, Docker, AWS, Redis, Kubernetes, Agile, Scrum, Backend, API',
            // Arabic bare conjunction dump
            'تسويق و حملات و علامة و محتوى و إعلانات و تحليلات و قيادة و تخطيط و إدارة و جودة',
            // Arabic bare comma dump
            'تطوير، برمجة، قواعد بيانات، سحابة، شبكات، أمن سيبراني، دعم فني، تحليل',
        ];

        foreach ($stuffedSummaries as $index => $summary) {
            $cv = $this->buildCvWithSummary($summary);
            $result = $this->scorer->score($cv, 'Software Engineer');

            $this->assertSame(
                1,
                $result['criteria']['summary']['score'],
                "Stuffed keyword dump #{$index} must be penalized to 1/5 summary score.",
            );
        }
    }

    public function test_general_category_filters_keywords_by_dominant_body_script(): void
    {
        // 1. Predominantly English CV with an Arabic target job title line -> English general keywords only
        $englishWithArabicTitle = <<<'CV'
Tariq Al-Mansoor
موظف تنسيق عام
tariq@example.com | +966551234567 | linkedin.com/in/tariq

Professional Summary
Detail-oriented operations coordinator with 5 years of experience in documentation, planning, and cross-functional collaboration.

Experience
Operations Coordinator, Horizon Group, 2020 - 2025
- Led daily communication and coordination across 4 regional warehouses.
- Managed quality and safety compliance audits, reducing incidents by 30%.
- Delivered weekly reporting and training sessions for 25 team members.

Education
Bachelor of Arts, 2019
CV;

        $enResult = $this->scorer->score($englishWithArabicTitle, 'موظف تنسيق عام');
        $this->assertSame('general', $enResult['category']);
        $enAllKeywords = array_merge($enResult['keywords_found'], $enResult['keywords_missing']);
        $this->assertNotEmpty($enAllKeywords);
        foreach ($enAllKeywords as $kw) {
            $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', $kw, "English-dominant general CV must not include Arabic keyword '{$kw}'.");
        }

        // 2. Predominantly Arabic CV with Latin email/LinkedIn and English target job title -> Arabic general keywords only
        $arabicWithLatinMetadata = <<<'CV'
سارة العتيبي
General Coordinator
sara.otaibi@example.com | +966509998877 | linkedin.com/in/sara-otaibi

الملخص المهني
أخصائية تنسيق وعمليات بخبرة خمس سنوات في التخطيط وإدارة الجودة وإعداد التقارير الدورية والتواصل مع الإدارات.

الخبرة المهنية
منسقة عمليات، شركة آفاق، 2020 - 2025
- قدت التنسيق والتواصل بين 6 أقسام تشغيلية ورفعت كفاءة العمل بنسبة 25%.
- نفذت برامج التدريب والتوثيق ومعايير السلامة والامتثال في 12 فرعاً.
- أعددت تقارير تحليل الأداء الأسبوعية للإدارة التنفيذية.

التعليم
بكالوريوس إدارة، جامعة الملك سعود، 2019
CV;

        $arResult = $this->scorer->score($arabicWithLatinMetadata, 'General Coordinator');
        $this->assertSame('general', $arResult['category']);
        $arAllKeywords = array_merge($arResult['keywords_found'], $arResult['keywords_missing']);
        $this->assertNotEmpty($arAllKeywords);
        foreach ($arAllKeywords as $kw) {
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $kw, "Arabic-dominant general CV must only include Arabic keywords, got '{$kw}'.");
        }

        // 3. Genuinely bilingual (~50/50) CV -> keeps both English and Arabic general keywords
        $bilingualCv = <<<'CV'
Khalid / خالد
General Specialist
khalid@example.com | +966551112233

Summary / الملخص
Experienced specialist in operations planning and quality reporting.
متخصص بخبرة عملية في التخطيط وإدارة الجودة وإعداد التقارير والتواصل.

Experience / الخبرة
Specialist, 2021 - 2025
- Improved team collaboration and documentation accuracy by 20%.
- حسنت عمليات التوثيق والتعاون بين الأقسام بنسبة 20%.
CV;

        $biResult = $this->scorer->score($bilingualCv, 'General Specialist');
        $this->assertSame('general', $biResult['category']);
        $biAll = array_merge($biResult['keywords_found'], $biResult['keywords_missing']);
        $hasArabicKw = collect($biAll)->contains(fn (string $kw): bool => (bool) preg_match('/\p{Arabic}/u', $kw));
        $hasLatinKw = collect($biAll)->contains(fn (string $kw): bool => ! preg_match('/\p{Arabic}/u', $kw));
        $this->assertTrue($hasArabicKw && $hasLatinKw, 'Genuinely bilingual general CV must evaluate both Arabic and English general keywords.');
    }

    public function test_infer_category_handles_arabic_spelling_variants_stems_and_diacritics(): void
    {
        $cases = [
            'صيدلي' => 'pharmacy',
            'صيديلي' => 'pharmacy',
            'الصيديلي الإكلينيكي' => 'pharmacy',
            'صيدلاني أول' => 'pharmacy',
            'صَيدَلِيّ' => 'pharmacy',
            'صـيديلي' => 'pharmacy',
            'دعايه طبيه' => 'pharmacy',
            'شؤون تنظيميه' => 'pharmacy',
            'تجاره الكترونيه' => 'ecommerce',
            'موارد بشريه' => 'hr',
            'اداره مشاريع' => 'management',
            'مساعد اداري' => 'administration',
            'خدمه عملاء' => 'administration',
            'علاقات حكوميه' => 'administration',
            'برمجه تطبيقات' => 'software',
            'ضمان جوده' => 'software',
            'مهندس سلامه' => 'engineering',
            'أخصائي تغذيه' => 'healthcare',
            'محامى شركات' => 'legal',
            'حوكمه وامتثال' => 'legal',
            'ضيافه وفنادق' => 'hospitality',
            'سياحه وسفر' => 'hospitality',
        ];

        foreach ($cases as $title => $expectedCategory) {
            $this->assertSame(
                $expectedCategory,
                AtsScoringService::inferCategory($title),
                "Title '{$title}' should infer category '{$expectedCategory}'.",
            );
        }
    }

    public function test_zero_metric_grounded_cv_is_not_double_penalized_in_keywords(): void
    {
        $zeroMetricGroundedCv = <<<'CV'
Maha Al-Dossary
Laravel Backend Developer
maha.dossary@example.com | +966 55 234 5678 | linkedin.com/in/maha-dossary | Riyadh

Professional Summary
Dedicated Laravel Backend Developer with deep hands-on experience designing modular backend platforms, REST APIs, and relational SQL databases within collaborative agile teams.

Skills
PHP, Laravel, API, SQL, Git, Agile, Scrum, Backend, JavaScript, React

Experience
Backend Developer, Horizon Digital Systems, 2021 - 2025
- Developed modular Laravel backend services and REST APIs for internal business workflows.
- Designed relational SQL schemas and optimized complex reporting queries across core modules.
- Collaborated with frontend React engineers using Git pull requests and agile Scrum sprints.
- Implemented automated test suites and clean code standards across backend repositories.
- Managed production release coordination and technical documentation for engineering teams.

Education
Bachelor of Computer Science, King Saud University, 2020

Certifications
AWS Certified Cloud Practitioner
CV;

        $zeroResult = $this->scorer->score($zeroMetricGroundedCv, 'Laravel Backend Developer');

        $this->assertSame('2.2', AtsScoringService::SCORER_VERSION);
        $this->assertSame('2.2', $zeroResult['scorer_version']);
        // Keywords are grounded in experience and NOT crushed to 8/30 despite 0 metrics
        $this->assertGreaterThan(
            12,
            $zeroResult['criteria']['keywords']['score'],
            'Grounded CV with 0 metrics must not be double-penalized in keywords.',
        );
        // Experience still penalizes missing metrics (0/11 quantified points -> max 9/20 from dates + verbs)
        $this->assertLessThanOrEqual(
            9,
            $zeroResult['criteria']['experience']['score'],
            'Missing metrics must still be strongly penalized in experienceScore().',
        );

        // Adding 5 quantified metrics raises experience significantly while keywords stay consistent
        $quantifiedCv = str_replace(
            [
                '- Developed modular Laravel backend services and REST APIs for internal business workflows.',
                '- Designed relational SQL schemas and optimized complex reporting queries across core modules.',
                '- Collaborated with frontend React engineers using Git pull requests and agile Scrum sprints.',
                '- Implemented automated test suites and clean code standards across backend repositories.',
                '- Managed production release coordination and technical documentation for engineering teams.',
            ],
            [
                '- Developed modular Laravel backend services and REST APIs serving 80,000 active users.',
                '- Designed relational SQL schemas and reduced query latency by 42% across core modules.',
                '- Collaborated with 6 frontend React engineers using Git and agile Scrum sprints, cutting defects by 30%.',
                '- Implemented automated test suites increasing code coverage by 55% across backend repositories.',
                '- Managed 24 quarterly production releases, saving 15 hours per week in deployment effort.',
            ],
            $zeroMetricGroundedCv,
        );

        $quantifiedResult = $this->scorer->score($quantifiedCv, 'Laravel Backend Developer');

        $this->assertGreaterThanOrEqual(
            $zeroResult['criteria']['experience']['score'] + 10,
            $quantifiedResult['criteria']['experience']['score'],
            'Adding 5 quantified metrics must reward experienceScore().',
        );
        $this->assertGreaterThan($zeroResult['total'], $quantifiedResult['total']);
    }

    public function test_blatant_keyword_stuffing_and_skills_only_dumps_remain_strongly_penalized(): void
    {
        // 1. Skills-only dump: >= 140 words and valid Experience section, but ZERO matched keywords in Experience
        $skillsOnlyDump = <<<'CV'
Tariq Al-Sulaiman
Laravel Backend Developer
tariq@example.com | +966 55 876 5432 | linkedin.com/in/tariq

Professional Summary
Motivated professional seeking a challenging role in a dynamic organization where I can contribute to company growth and work effectively with colleagues across departments.

Skills
PHP, Laravel, API, SQL, Git, Agile, Scrum, Backend, JavaScript, React, Python, Node

Experience
Office Coordinator, General Trading Company, 2020 - 2025
- Attended weekly departmental meetings and prepared general attendance notes for office staff.
- Assisted visitors at the reception desk and forwarded incoming phone calls to relevant personnel.
- Organized physical folders, stationery supplies, and meeting room calendars for administrative staff.
- Supported event logistics, travel bookings, and routine office correspondence across branches.
- Helped onboard new administrative clerks with basic workplace policies and daily schedules.

Education
Bachelor of Arts, 2019
CV;

        $skillsOnlyResult = $this->scorer->score($skillsOnlyDump, 'Laravel Backend Developer');
        $this->assertLessThanOrEqual(
            12,
            $skillsOnlyResult['criteria']['keywords']['score'],
            'Skills-only keyword dump with zero keywords in experience must be capped at <= 12.',
        );

        // 2. Ultra-short stub (<= 5 lines)
        $shortStub = "Ali\nLaravel Backend Developer\nPHP Laravel API SQL Git Agile Scrum Backend JavaScript React Python Node";
        $stubResult = $this->scorer->score($shortStub, 'Laravel Backend Developer');
        $this->assertLessThanOrEqual(
            6,
            $stubResult['criteria']['keywords']['score'],
            'Ultra-short keyword stub (<= 5 lines) must be capped at <= 6.',
        );

        // 3. High-density keyword stuffing (> 0.08 density across > 5 lines)
        $highDensityCv = <<<'CV'
Sami Test
Laravel Backend Developer
sami@example.com | +966 50 111 2222

Summary
PHP Laravel API SQL Git Agile Scrum Backend JavaScript React Python Node Flutter.

Skills
PHP, Laravel, API, SQL, Git, Agile, Scrum, Backend, JavaScript, React, Python, Node

Experience
Developer, 2021 - 2025
- PHP Laravel API SQL Git Agile Scrum Backend.
- JavaScript React Python Node Flutter.

Education
Bachelor 2020
CV;

        $highDensityResult = $this->scorer->score($highDensityCv, 'Laravel Backend Developer');
        $this->assertLessThanOrEqual(
            6,
            $highDensityResult['criteria']['keywords']['score'],
            'High-density keyword stuffing must be capped at <= 6.',
        );
    }

    public function test_concave_keyword_curve_has_diminishing_returns_and_preserves_raw_job_match(): void
    {
        $jd = 'We require expertise in Terraform, Kubernetes, Prometheus, Grafana, Kafka, Elasticsearch, Vault, Helm, Ansible, and Istio.';

        $baseCv = <<<'CV'
Rami Al-Ghamdi
Platform Engineer
rami@example.com | +966 55 333 4444 | linkedin.com/in/rami

Professional Summary
Experienced platform engineer focused on cloud reliability, infrastructure automation, and production observability for distributed enterprise applications across regional data centers.

Experience
Platform Engineer, CloudScale Corp, 2021 - 2025
- Built and maintained resilient production infrastructure using __TERMS__ across multi-region clusters serving 50,000 users.
- Reduced incident recovery time by 40% through standardized runbooks and automated health checks.
- Delivered 20+ infrastructure modernization initiatives with 99.95% service availability.
- Collaborated with application engineering squads to streamline deployment workflows and operational readiness.

Education
Bachelor of Computer Engineering, 2020
CV;

        $cv3 = str_replace('__TERMS__', 'Terraform, Kubernetes, and Prometheus', $baseCv);
        $cv6 = str_replace('__TERMS__', 'Terraform, Kubernetes, Prometheus, Grafana, Kafka, and Elasticsearch', $baseCv);
        $cv10 = str_replace('__TERMS__', 'Terraform, Kubernetes, Prometheus, Grafana, Kafka, Elasticsearch, Vault, Helm, Ansible, and Istio', $baseCv);

        $r3 = $this->scorer->score($cv3, 'Platform Engineer', null, $jd);
        $r6 = $this->scorer->score($cv6, 'Platform Engineer', null, $jd);
        $r10 = $this->scorer->score($cv10, 'Platform Engineer', null, $jd);

        // Raw job_match must reflect linear term coverage, not the concave curve
        $totalTerms = count($this->scorer->extractJobTerms($jd));
        $this->assertGreaterThanOrEqual(10, $totalTerms);

        foreach ([$r3, $r6, $r10] as $result) {
            $expectedRawMatch = (int) round((count($result['keywords_found']) / $totalTerms) * 100);
            $this->assertSame($expectedRawMatch, $result['job_match']);
        }
        $this->assertLessThan($r6['job_match'], $r3['job_match']);
        $this->assertLessThan($r10['job_match'], $r6['job_match']);

        $k3 = $r3['criteria']['keywords']['score'];
        $k6 = $r6['criteria']['keywords']['score'];
        $k10 = $r10['criteria']['keywords']['score'];

        // Monotonicity + diminishing marginal returns (first 3 terms gain more base pts than last 4 terms)
        $this->assertLessThan($k6, $k3);
        $this->assertLessThanOrEqual($k10, $k6);
        $this->assertGreaterThan($k10 - $k6, $k3 - 9, 'Concave curve should award more base points for early coverage than final coverage.');
    }

    public function test_job_description_terms_are_never_script_filtered_when_category_is_general(): void
    {
        // 1. Arabic-dominant CV + general title + English JD
        $arabicCv = <<<'CV'
سارة العتيبي
منسقة عمليات
sara@example.com | +966509998877 | linkedin.com/in/sara-otaibi

الملخص المهني
أخصائية تنسيق وعمليات بخبرة خمس سنوات في التخطيط وإدارة أنظمة ERP و SAP وإعداد التقارير الدورية.

الخبرة المهنية
منسقة عمليات، شركة آفاق، 2020 - 2025
- قدت تشغيل نظام SAP وتكامل بيانات ERP عبر 6 أقسام تشغيلية ورفعت الكفاءة بنسبة 25%.
- أعددت تقارير تحليل الأداء الأسبوعية للإدارة التنفيذية.

التعليم
بكالوريوس إدارة، جامعة الملك سعود، 2019
CV;

        $englishJd = 'We need an Operations Coordinator experienced with SAP, ERP, Procurement, and Budgeting workflows.';
        $arResult = $this->scorer->score($arabicCv, 'Operations Coordinator', null, $englishJd);

        $this->assertSame('general', $arResult['category']);
        $this->assertSame('job_description', $arResult['keyword_source']);
        $this->assertNotEmpty($arResult['keywords_found']);
        $this->assertContains('sap', $arResult['keywords_found']);
        $this->assertContains('erp', $arResult['keywords_found']);
        $this->assertGreaterThan(0, $arResult['job_match']);
        $this->assertGreaterThan(0, $arResult['criteria']['keywords']['score']);

        // 2. English-dominant CV + general title + Arabic JD
        $englishCv = <<<'CV'
Tariq Al-Mansoor
Operations Coordinator
tariq@example.com | +966551234567 | linkedin.com/in/tariq

Professional Summary
Operations coordinator experienced in daily reporting, التخطيط, and التنسيق across regional offices.

Experience
Operations Coordinator, Horizon Group, 2020 - 2025
- Led التخطيط and التنسيق across 4 warehouses, improving throughput by 25%.

Education
Bachelor of Arts, 2019
CV;

        $arabicJd = 'نبحث عن منسق عمليات متمكن في التخطيط والتنسيق والمشتريات والميزانية.';
        $enResult = $this->scorer->score($englishCv, 'Operations Coordinator', null, $arabicJd);

        $this->assertSame('general', $enResult['category']);
        $this->assertSame('job_description', $enResult['keyword_source']);
        $this->assertNotEmpty($enResult['keywords_found']);
        $this->assertGreaterThan(0, $enResult['job_match']);
    }

    public function test_match_keyword_enforces_whole_word_boundaries_for_alternation_stems(): void
    {
        $decoyCv = <<<'CV'
Omar Al-Qahtani
General Specialist
omar@example.com | +966551112233

Summary
Worked at Taqa in Qatar on aqueducts and avoided unsafe conditions while maintaining a safeguard checklist.

Experience
Specialist, Taqa Group, 2020 - 2025
- Documented forest conservation interests and crest measurements across 12 sites.
- Reviewed sequel publications and avoided unsafe field procedures.

Education
Bachelor of Science, 2019
CV;

        $generalResult = $this->scorer->score($decoyCv, 'General Specialist');
        $this->assertNotContains('safety', $generalResult['keywords_found'], '"unsafe"/"safeguard" must not match stem "safe".');
        $this->assertNotContains('quality', $generalResult['keywords_found'], '"Taqa"/"Qatar"/"aqueducts" must not match stem "qa".');

        $softwareJdResult = $this->scorer->score($decoyCv, 'Software Developer', 'software');
        $this->assertNotContains('api', $softwareJdResult['keywords_found'], '"forest"/"interests"/"crest" must not match stem "rest".');
        $this->assertNotContains('sql', $softwareJdResult['keywords_found'], '"sequel" must not match stem "sql".');

        // Standalone whole-word stem variants MUST still match
        $legitCv = <<<'CV'
Omar Al-Qahtani
Backend Developer
omar@example.com | +966551112233

Summary
Built RESTful services with PostgreSQL and back-end QA pipelines while ensuring safe deployments.

Experience
Backend Developer, CloudCo, 2021 - 2025
- Designed REST endpoints and PostgreSQL schemas with automated QA checks.
- Maintained safe production rollouts across 10 microservices.

Education
Bachelor of Computer Science, 2020
CV;

        $legitSoftware = $this->scorer->score($legitCv, 'Backend Developer', 'software');
        $this->assertContains('api', $legitSoftware['keywords_found']);
        $this->assertContains('sql', $legitSoftware['keywords_found']);
        $this->assertContains('backend', $legitSoftware['keywords_found']);

        $legitGeneral = $this->scorer->score($legitCv, 'General Specialist', 'general');
        $this->assertContains('quality', $legitGeneral['keywords_found']);
        $this->assertContains('safety', $legitGeneral['keywords_found']);
    }

    public function test_has_phone_rejects_month_year_and_iso_date_ranges_without_skipping_quantified_lines(): void
    {
        $dateRanges = [
            '01.2020 - 06.2023',
            '03/2019 - 11/2022',
            '2020-01 - 2023-06',
            '2019/04 - 2024/02',
            '2020-01-15 - 2023-06-30',
            '15.01.2020 - 30.06.2023',
        ];

        foreach ($dateRanges as $range) {
            $cv = <<<CV
Noura Al-Mutairi
Operations Analyst
noura@example.com

Summary
Operations analyst with strong experience in reporting, planning, and cross-functional workflow improvements.

Experience
Operations Analyst, Gulf Corp
- {$range}: Increased revenue by 35% across 200 clients.
- Reduced fulfillment errors by 30% through standardized checklists.
- Managed 40+ vendor accounts with 98% on-time delivery.

Education
Bachelor of Business Administration, 2018
CV;

            $result = $this->scorer->score($cv, 'Operations Analyst');
            $this->assertSame(
                2,
                $result['criteria']['contact']['score'],
                "Date range '{$range}' must not be matched as a phone number.",
            );
            $this->assertGreaterThanOrEqual(
                14,
                $result['criteria']['experience']['score'],
                "Quantified achievement on the same line as '{$range}' must still be counted.",
            );
        }
    }

    public function test_infer_category_prioritizes_domain_specialties_over_management_and_uses_word_boundary_for_hr(): void
    {
        $cases = [
            'Sales Manager' => 'sales',
            'Sales Director' => 'sales',
            'Head of Business Development' => 'sales',
            'مدير مبيعات' => 'sales',
            'Finance Manager' => 'finance',
            'Financial Director' => 'finance',
            'مدير مالي' => 'finance',
            'HR Manager' => 'hr',
            'HR Director' => 'hr',
            'HR Specialist' => 'hr',
            'مدير موارد بشرية' => 'hr',
            'Operations Manager' => 'management',
            'Program Director' => 'management',
            'Consultant - Bahrain' => 'general',
            'Threshold Analyst' => 'data',
            'Chronicle Editor' => 'general',
        ];

        foreach ($cases as $title => $expected) {
            $this->assertSame(
                $expected,
                AtsScoringService::inferCategory($title),
                "Title '{$title}' should infer '{$expected}'.",
            );
        }
    }

    public function test_arabic_ordering_bonus_and_numbered_bullet_detection(): void
    {
        // 1. Arabic CV with الخبرات before المؤهلات (and موهلات variant) earns +2 ordering bonus vs reversed (+1)
        $orderedAr = <<<'CV'
الخبرات العملية
مهندس برمجيات، شركة تقنية، 2021 - 2025
- طورت خدمات خلفية تخدم 50,000 مستخدم بنسبة توفر 99.9%.

المؤهلات العلمية
بكالوريوس علوم الحاسب، جامعة الملك سعود، 2020

المهارات
PHP, Laravel, SQL, Git, Docker
CV;

        $reversedAr = <<<'CV'
المؤهلات العلمية
بكالوريوس علوم الحاسب، جامعة الملك سعود، 2020

الخبرات العملية
مهندس برمجيات، شركة تقنية، 2021 - 2025
- طورت خدمات خلفية تخدم 50,000 مستخدم بنسبة توفر 99.9%.

المهارات
PHP, Laravel, SQL, Git, Docker
CV;

        $orderedScore = $this->scorer->score($orderedAr, 'مهندس برمجيات');
        $reversedScore = $this->scorer->score($reversedAr, 'مهندس برمجيات');
        $this->assertSame(
            $reversedScore['criteria']['structure']['score'] + 1,
            $orderedScore['criteria']['structure']['score'],
            'Experience before المؤهلات العلمية (even at offset 0) must earn the +2 ordering bonus instead of +1.',
        );

        // 2. Numbered list (1. / 2)) earns +3 bullet credit; plain prose starting with a digit does not
        $numberedBulletsCv = <<<'CV'
Sara Test
Software Engineer
sara@example.com

Summary
Software engineer focused on backend services and reliable APIs.

Experience
Software Engineer, Acme, 2021 - 2025
1. Built payment APIs serving 40,000 users.
2. Reduced query latency by 35%.

Education
Bachelor of Computer Science, 2020
CV;

        $proseDigitCv = <<<'CV'
Sara Test
Software Engineer
sara@example.com

Summary
5 years of experience in backend services and reliable APIs.

Experience
Software Engineer, Acme, 2021 - 2025
Built payment APIs serving 40,000 users.
Reduced query latency by 35%.

Education
Bachelor of Computer Science, 2020
CV;

        $numberedResult = $this->scorer->score($numberedBulletsCv, 'Software Engineer');
        $proseResult = $this->scorer->score($proseDigitCv, 'Software Engineer');
        $this->assertSame(
            $proseResult['criteria']['format']['score'] + 3,
            $numberedResult['criteria']['format']['score'],
            'Numbered bullets (1. ...) must earn +3 format credit while digit-leading prose must not.',
        );
    }

    public function test_sync_enhance_from_analysis_overlays_document_extracts_contacts_and_h3_sections(): void
    {
        $sourceResume = <<<'CV'
# Sara Al-Harbi
sara@aramco.com.sa | Riyadh

## Summary
Backend engineer with experience in Laravel and PostgreSQL.

## Experience
### Backend Engineer | FinTech Co
2021 - 2025
- Built internal APIs serving 50,000 customers.

## Education
### B.Sc. Computer Science | King Saud University
2020

## Certifications
### AWS Certified Developer
2023
CV;

        $aiMarkdown = <<<'MD'
## Professional Summary
Senior Laravel Backend Engineer with proven impact scaling high-throughput APIs for 50,000 customers.

## Core Skills
PHP, Laravel, PostgreSQL, Redis, Docker

## Experience
### Senior Backend Engineer | FinTech Co | 2021 - 2025
- Architected Laravel APIs serving 50,000 customers with 99.95% uptime.

## Education
B.Sc. Computer Science, King Saud University, 2020

## Certifications
AWS Certified Developer, 2023
MD;

        $provider = new class($aiMarkdown) implements CvAiProvider
        {
            public function __construct(private readonly string $markdown) {}

            public function isConfigured(): bool
            {
                return true;
            }

            public function analysisAdvice(array $score, string $resumeText, string $jobTitle, ?string $jobDescription = null): array
            {
                return [];
            }

            public function generateCv(array $data): array
            {
                return [];
            }

            public function enhanceFromAnalysis(array $data): array
            {
                return [
                    'headline' => 'AI Enhanced Senior Laravel Architect',
                    'cv_markdown' => $this->markdown,
                    'ats_notes' => [],
                    'missing_information' => [],
                    'preserved_facts' => [],
                    'added_facts' => [],
                ];
            }

            public function enhanceJobDescription(string $jobTitle, ?string $jobDescription, string $language): array
            {
                return [];
            }

            public function enhanceCvField(string $field, string $draft, string $jobTitle, string $language): array
            {
                return [];
            }

            public function classifyDocument(string $text): array
            {
                return [];
            }

            public function jobMatchAdvice(array $cvSnapshot, string $jobDescription, string $language): array
            {
                return [];
            }
        };
        $this->app->instance(CvAiProvider::class, $provider);

        $user = User::factory()->create();
        $analysis = CvAnalysis::create([
            'user_id' => $user->id,
            'target_job_title' => 'Senior Backend Engineer',
            'input_method' => 'paste',
            'resume_text' => $sourceResume,
            'score_total' => 65,
            'grade' => 'C',
            'scorer_version' => AtsScoringService::SCORER_VERSION,
            'category' => 'software',
            'criteria' => [],
            'strengths' => [],
            'weaknesses' => [],
            'keywords_found' => ['Laravel', 'PostgreSQL'],
            'keywords_missing' => ['Redis'],
            'quick_wins' => [],
            'ai_status' => AiStatus::Completed,
        ]);

        // Sync request (no X-Sirati-Async header)
        $response = $this->actingAs($user, 'sanctum')
            ->postJson("/api/cv-analyses/{$analysis->id}/generated-cv");

        $response->assertCreated();
        $generatedCv = GeneratedCv::findOrFail($response->json('data.id'));

        // C7: Multi-label domain email preserved; year range NOT extracted as phone
        $this->assertSame('sara@aramco.com.sa', $generatedCv->email);
        $this->assertNull($generatedCv->phone);

        // C9: H3 subheadings under ## Education and ## Certifications preserved in form_payload
        $this->assertStringContainsString('B.Sc. Computer Science', (string) ($generatedCv->form_payload['education_input'] ?? ''));
        $this->assertStringContainsString('AWS Certified Developer', (string) ($generatedCv->form_payload['certifications_input'] ?? ''));

        // C6: Sync completion overlaid AI headline & rewritten summary into structured document
        $this->assertSame(AiStatus::Completed, $generatedCv->ai_status);
        $this->assertSame('AI Enhanced Senior Laravel Architect', data_get($generatedCv->document, 'personal.headline.en'));
        $this->assertStringContainsString('50,000 customers', (string) data_get($generatedCv->document, 'summary.en'));
    }

    public function test_sync_enhance_from_analysis_keeps_valid_first_draft_when_invariant_retry_throws(): void
    {
        $sourceResume = <<<'CV'
# Khalid Test
khalid@example.com | +966 55 123 4567

## Summary
Backend engineer with 5 years of experience.

## Experience
Backend Engineer | Acme | 2021 - 2025
- Reduced API latency by 42% across core services.

## Education
B.Sc. Computer Science, 2020
CV;

        $firstDraft = <<<'MD'
## Professional Summary
Backend engineer with 5 years of experience building scalable APIs.

## Core Skills
PHP, Laravel, SQL

## Experience
### Backend Engineer | Acme | 2021 - 2025
- Improved API performance across core services.

## Education
B.Sc. Computer Science, 2020
MD;

        $provider = new class($firstDraft) implements CvAiProvider
        {
            public int $calls = 0;

            public function __construct(private readonly string $firstDraft) {}

            public function isConfigured(): bool
            {
                return true;
            }

            public function analysisAdvice(array $score, string $resumeText, string $jobTitle, ?string $jobDescription = null): array
            {
                return [];
            }

            public function generateCv(array $data): array
            {
                return [];
            }

            public function enhanceFromAnalysis(array $data): array
            {
                $this->calls++;
                if ($this->calls === 1) {
                    return [
                        'headline' => 'Backend Engineer',
                        'cv_markdown' => $this->firstDraft,
                        'ats_notes' => [],
                        'missing_information' => [],
                        'preserved_facts' => [],
                        'added_facts' => [],
                    ];
                }

                throw new \RuntimeException('Simulated retry timeout');
            }

            public function enhanceJobDescription(string $jobTitle, ?string $jobDescription, string $language): array
            {
                return [];
            }

            public function enhanceCvField(string $field, string $draft, string $jobTitle, string $language): array
            {
                return [];
            }

            public function classifyDocument(string $text): array
            {
                return [];
            }

            public function jobMatchAdvice(array $cvSnapshot, string $jobDescription, string $language): array
            {
                return [];
            }
        };
        $this->app->instance(CvAiProvider::class, $provider);

        $user = User::factory()->create();
        $analysis = CvAnalysis::create([
            'user_id' => $user->id,
            'target_job_title' => 'Backend Engineer',
            'input_method' => 'paste',
            'resume_text' => $sourceResume,
            'score_total' => 70,
            'grade' => 'B',
            'scorer_version' => AtsScoringService::SCORER_VERSION,
            'category' => 'software',
            'criteria' => [],
            'strengths' => [],
            'weaknesses' => [],
            'keywords_found' => ['PHP'],
            'keywords_missing' => [],
            'quick_wins' => [],
            'ai_status' => AiStatus::Completed,
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson("/api/cv-analyses/{$analysis->id}/generated-cv");

        $response->assertCreated();
        $generatedCv = GeneratedCv::findOrFail($response->json('data.id'));

        $this->assertSame(2, $provider->calls, 'Invariant retry should have been attempted once.');
        $this->assertSame(AiStatus::Completed, $generatedCv->ai_status);
        $this->assertNull($generatedCv->ai_error);
        $this->assertStringContainsString('Improved API performance across core services.', $generatedCv->generated_markdown);
    }

    private function buildCvWithSummary(string $summary): string
    {
        return <<<CV
Faisal Al-Zahrani
Software Engineer
faisal@example.com | +966551234567 | linkedin.com/in/faisal

Professional Summary
{$summary}

Experience
Software Engineer, TechCorp, 2021 - 2025
- Developed backend services serving 50,000 users with 99.9% availability.
- Reduced database query latency by 40% across core endpoints.
- Automated deployment pipelines, cutting release time by 50%.

Skills
PHP, Laravel, SQL, Git, Docker, Agile

Education
Bachelor of Computer Science, 2020
CV;
    }

    private function fakeConfiguredProvider(string $markdown): CvAiProvider
    {
        return new class($markdown) implements CvAiProvider
        {
            public function __construct(private readonly string $markdown) {}

            public function isConfigured(): bool
            {
                return true;
            }

            public function analysisAdvice(array $score, string $resumeText, string $jobTitle, ?string $jobDescription = null): array
            {
                return [
                    'executive_summary' => 'Strong CV.',
                    'top_priorities' => [],
                    'rewritten_summary' => 'Strong summary.',
                    'keyword_recommendations' => [],
                    'bullet_improvements' => [],
                    'warnings' => [],
                ];
            }

            public function generateCv(array $data): array
            {
                return [
                    'headline' => (string) ($data['target_job_title'] ?? 'Engineer'),
                    'summary' => 'Generated summary.',
                    'skills' => ['PHP', 'Laravel'],
                    'cv_markdown' => $this->markdown,
                    'ats_notes' => ['Keep metrics visible.'],
                    'missing_information' => [],
                ];
            }

            public function enhanceFromAnalysis(array $data): array
            {
                return [
                    'headline' => (string) ($data['target_job_title'] ?? 'Engineer'),
                    'cv_markdown' => $this->markdown,
                    'ats_notes' => ['Keep metrics visible.'],
                    'missing_information' => [],
                    'preserved_facts' => [],
                    'added_facts' => [],
                ];
            }

            public function enhanceJobDescription(string $jobTitle, ?string $jobDescription, string $language): array
            {
                return [
                    'enhanced_description' => (string) $jobDescription,
                    'suggested_keywords' => [],
                    'responsibilities' => [],
                    'requirements' => [],
                ];
            }

            public function enhanceCvField(string $field, string $draft, string $jobTitle, string $language): array
            {
                return [
                    'enhanced_text' => $draft,
                    'changes_made' => [],
                    'missing_facts' => [],
                    'ats_keywords_added' => [],
                    'unverified_claims' => [],
                ];
            }

            public function classifyDocument(string $text): array
            {
                return [
                    'is_resume' => true,
                    'document_type' => 'resume',
                    'confidence' => 1.0,
                    'reason_ar' => 'سيرة ذاتية',
                    'reason_en' => 'Resume',
                ];
            }

            public function jobMatchAdvice(array $cvSnapshot, string $jobDescription, string $language): array
            {
                return [
                    'executive_summary' => '',
                    'strengths' => [],
                    'gaps' => [],
                    'suggestions' => [],
                ];
            }
        };
    }
}
