<?php

namespace Tests\Unit;

use App\Cv\Certification;
use App\Cv\CvDocument;
use App\Cv\CvTextLayout;
use App\Cv\LegacySectionParser;
use App\Cv\LocalizedText;
use App\Cv\Project;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Invariants of the CV ingestion boundary (B27, B28, B29, W2-7-6), stated over
 * classes of input (every Arabic letter/mark, arbitrary tool names, arbitrary
 * third header slots) rather than the single strings that exposed them.
 */
class P1CvParsingTest extends TestCase
{
    /**
     * Every Arabic-block letter or mark: lead bytes 0xD8/0xD9 and continuation
     * bytes (0x80, 0x93, 0x94 ...) that a byte-wise trim() charlist would eat.
     *
     * @return array<string, array{string}>
     */
    public static function arabicCharacters(): array
    {
        $cases = [];
        for ($codepoint = 0x0600; $codepoint <= 0x06FF; $codepoint++) {
            $char = mb_chr($codepoint, 'UTF-8');
            if ($char !== false && preg_match('/^[\p{L}\p{M}]$/u', $char) === 1) {
                $cases[sprintf('U+%04X', $codepoint)] = [$char];
            }
        }

        return $cases;
    }

    // ---------------------------------------------------------------- B27

    #[DataProvider('arabicCharacters')]
    public function test_language_label_split_never_corrupts_utf8_at_either_edge(string $char): void
    {
        $name = $char.'ab';
        $level = $char.'cd'.$char;

        $entries = LegacySectionParser::languages("اللغة: {$name} {$level}", 'ar');

        $this->assertCount(1, $entries);
        $this->assertSame($name, $entries[0]->name->ar);
        $this->assertSame($level, $entries[0]->level->ar);
        $this->assertNotFalse(json_encode($entries[0]->toArray()), 'Parsed entry must stay valid UTF-8.');
    }

    public function test_language_label_split_still_trims_ascii_and_dash_punctuation(): void
    {
        $entries = LegacySectionParser::languages('Language: English Fluent -', 'en');

        $this->assertSame('English', $entries[0]->name->en);
        $this->assertSame('Fluent', $entries[0]->level->en);
    }

    #[DataProvider('emptyDuplicateHeadings')]
    public function test_repeated_empty_section_never_wipes_the_earlier_body(string $first, string $second, string $sectionKey): void
    {
        $markdown = "## {$first}\nBody line one\nBody line two\n\n## {$second}\n";

        $sections = LegacySectionParser::markdownSections($markdown);

        $this->assertSame("Body line one\nBody line two", $sections[$sectionKey]);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function emptyDuplicateHeadings(): array
    {
        return [
            'experience + volunteer experience' => ['Professional Experience', 'Volunteer Experience', 'experience'],
            'arabic experience twice' => ['الخبرات العملية', 'الخبرة التطوعية', 'experience'],
            'skills twice' => ['Skills', 'Technical Skills', 'skills'],
            'projects twice' => ['Projects', 'مشاريع', 'projects'],
        ];
    }

    public function test_a_non_empty_repeat_still_appends_and_an_empty_first_heading_is_filled(): void
    {
        $appended = LegacySectionParser::markdownSections("## Experience\nA\n\n## Volunteer Experience\nB\n");
        $this->assertSame("A\n\nB", $appended['experience']);

        $filled = LegacySectionParser::markdownSections("## Experience\n\n## Volunteer Experience\nB\n");
        $this->assertSame('B', $filled['experience']);
    }

    #[DataProvider('preambles')]
    public function test_preamble_contact_text_never_becomes_any_section(string $preamble): void
    {
        $sections = LegacySectionParser::markdownSections($preamble."\n\n## Experience\nEngineer, Acme, 2020 - 2022\n");

        $this->assertSame(['experience'], array_keys($sections));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function preambles(): array
    {
        return [
            'name + email' => ["# Sara Ahmed - Project Manager\nsara@example.com"],
            'first line reads as a projects heading' => ["Projects Lead\nsara@example.com"],
            'first line reads as a skills heading' => ["Skills Trainer\n+966 555 0100"],
            'arabic name + email' => ["# سارة أحمد - مديرة مشاريع\nsara@example.com"],
            'custom-looking heading' => ["Hello World\nsara@example.com"],
        ];
    }

    public function test_markdown_without_any_heading_has_no_sections(): void
    {
        $this->assertSame([], LegacySectionParser::markdownSections("Sara Ahmed\nsara@example.com"));
    }

    public function test_overlay_keeps_experience_and_does_not_leak_the_email_into_projects(): void
    {
        $markdown = "# Sara Ahmed - Project Manager\nsara@example.com\n\n"
            ."## Professional Experience\nProject Manager, Acme, 2019 - 2023\n- Shipped things.\n\n"
            ."## Volunteer Experience\n";

        $document = (new CvDocument)->overlayGeneratedMarkdown($markdown, 'en');

        $this->assertCount(1, $document->experience ?? []);
        $this->assertEmpty($document->projects ?? []);
        $this->assertNotFalse(json_encode($document->toArray()));
    }

    // ------------------------------------------------------------- W2-7-6

    #[DataProvider('thirdSlots')]
    public function test_education_third_pipe_slot_is_preserved(string $third): void
    {
        $entries = LegacySectionParser::education("BSc Computer Science | King Saud University | {$third}", 'en');

        $this->assertCount(1, $entries);
        $this->assertSame('King Saud University', $entries[0]->institution->en);
        $this->assertStringContainsString($third, $entries[0]->narrative->en);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function thirdSlots(): array
    {
        return [
            'gpa' => ['GPA 3.9'],
            'arabic' => ['المعدل التراكمي ٣٫٩'],
            'honours' => ['First Class Honours'],
            'location-like' => ['Riyadh, Saudi Arabia'],
        ];
    }

    public function test_education_third_slot_leads_and_details_follow(): void
    {
        $entries = LegacySectionParser::education("BSc | MIT | GPA 3.9\n- Dean's list", 'en');

        $this->assertSame("GPA 3.9\nDean's list", $entries[0]->narrative->en);
    }

    public function test_education_without_a_third_slot_is_unchanged(): void
    {
        $entries = LegacySectionParser::education("BSc | MIT\n- Dean's list", 'en');

        $this->assertSame("Dean's list", $entries[0]->narrative->en);
    }

    // ---------------------------------------------------------------- B28

    public function test_categorized_skills_split_on_the_arabic_comma(): void
    {
        $document = CvDocument::fromLegacy(['language' => 'ar', 'skills_input' => "البرمجة: PHP، لارافيل، Vue\nاللغات | عربي، إنجليزي"]);

        $this->assertSame(
            [['البرمجة', 'PHP'], ['البرمجة', 'لارافيل'], ['البرمجة', 'Vue'], ['اللغات', 'عربي'], ['اللغات', 'إنجليزي']],
            array_map(fn ($skill): array => [$skill->category->ar, $skill->name->ar], $document->skills),
        );
    }

    public function test_categorized_skills_still_split_on_latin_separators(): void
    {
        $document = CvDocument::fromLegacy(['language' => 'en', 'skills_input' => 'Backend: PHP, Go; Rust']);

        $this->assertSame(['PHP', 'Go', 'Rust'], array_map(fn ($skill): string => $skill->name->en, $document->skills));
    }

    public function test_editorial_notes_never_become_skills_from_form_or_generated_markdown(): void
    {
        $fromForm = CvDocument::fromLegacy([
            'language' => 'en',
            'skills_input' => "PHP, Go\nEditor note: shorten this list\nملاحظات المحرر: أضف مهارات\nTODO: more",
        ]);
        $this->assertSame(['PHP', 'Go'], array_map(fn ($skill): string => $skill->name->en, $fromForm->skills));

        $overlaid = (new CvDocument)->overlayGeneratedMarkdown("## Skills\nPHP, Go\nRequired improvements: add metrics\n", 'en');
        $this->assertSame(['PHP', 'Go'], array_map(fn ($skill): string => $skill->name->en, $overlaid->skills));
    }

    public function test_project_role_survives_resolution_even_without_a_name(): void
    {
        $named = new Project(
            name: LocalizedText::forLanguage('en', 'Atlas'),
            role: LocalizedText::forLanguage('en', 'Tech Lead'),
            url: 'https://example.com',
        );
        $roleOnly = new Project(role: LocalizedText::forLanguage('en', 'Mentor'));

        foreach ([[$named, 'Tech Lead'], [$roleOnly, 'Mentor']] as [$project, $role]) {
            $document = new CvDocument(exportLanguage: 'en', projects: [$project]);

            $this->assertContains('projects', $document->populatedSectionKeys());
            $section = $this->section($document->resolve('en')->structuredSections, 'projects');
            $this->assertSame($role, $section['entries'][0]['role']);
            $this->assertStringContainsString($role, $section['entries'][0]['subtitle']);
        }
        $this->assertStringContainsString(
            'https://example.com',
            $this->section((new CvDocument(exportLanguage: 'en', projects: [$named]))->resolve('en')->structuredSections, 'projects')['entries'][0]['subtitle'],
        );
    }

    public function test_project_role_survives_a_parse_round_trip(): void
    {
        $document = (new CvDocument)->overlayGeneratedMarkdown("## Projects\nAtlas | Tech Lead\n- Built it.\n", 'en');

        $this->assertSame('Tech Lead', $document->projects[0]->role->en);
        $section = $this->section($document->resolve('en')->structuredSections, 'projects');
        $this->assertSame('Tech Lead', $section['entries'][0]['role']);
    }

    #[DataProvider('issuers')]
    public function test_issuer_only_certification_is_populated_and_rendered(string $issuer): void
    {
        $document = new CvDocument(exportLanguage: 'en', certifications: [
            new Certification(issuer: LocalizedText::forLanguage('en', $issuer)),
        ]);

        $this->assertContains('certifications', $document->populatedSectionKeys());
        $resolved = $document->resolve('en');
        $this->assertContains('certifications', $resolved->sectionOrder);
        $this->assertSame($issuer, $this->section($resolved->structuredSections, 'certifications')['entries'][0]['subtitle']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function issuers(): array
    {
        return ['latin' => ['PMI'], 'arabic' => ['الهيئة السعودية للمهندسين']];
    }

    public function test_empty_certification_is_still_not_populated(): void
    {
        $this->assertNotContains('certifications', (new CvDocument(certifications: [new Certification]))->populatedSectionKeys());
    }

    // ---------------------------------------------------------------- B29

    /**
     * @return array<string, array{string}>
     */
    public static function toolLines(): array
    {
        return [
            'excel + office' => ["MS Excel\nMS Office"],
            'office suite' => ["MS Office\nMS Word\nMS Project"],
            'bs tools' => ["BS Notes\nMS Teams"],
            'lowercase' => ["ms excel\nms access"],
        ];
    }

    #[DataProvider('toolLines')]
    public function test_tool_names_starting_with_ms_or_bs_are_not_qualifications(string $block): void
    {
        $this->assertCount(1, CvTextLayout::splitQualifications($block));
        $this->assertCount(1, LegacySectionParser::education($block, 'en'));
    }

    #[DataProvider('realMasterAndBachelorLines')]
    public function test_real_ms_bs_degrees_still_open_a_qualification(string $line): void
    {
        $this->assertTrue(CvTextLayout::opensQualification($line));
        $this->assertCount(2, CvTextLayout::splitQualifications("PhD Physics\n{$line}"));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function realMasterAndBachelorLines(): array
    {
        return [
            'M.S.' => ['M.S. Computer Science'],
            'M.S, comma' => ['M.S, Computer Science'],
            'B.S.' => ['B.S. Physics, 2015'],
            'ms in' => ['MS in Computer Science'],
            'bs of' => ['BS of Engineering'],
            'bachelor' => ['Bachelor of Science'],
            'bsc' => ['BSc Mathematics'],
        ];
    }

    public function test_empty_authority_does_not_wipe_the_issuer(): void
    {
        $tidied = CvTextLayout::tidyDocument(['certifications' => [[
            'name' => ['ar' => '', 'en' => 'Project Management'],
            'authority' => ['ar' => '', 'en' => ''],
            'issuer' => ['ar' => '', 'en' => 'PMI'],
        ]]]);

        $entry = $tidied['certifications'][0];
        $this->assertSame('PMI', $entry['authority']['en']);
        $this->assertSame('PMI', $entry['issuer']['en']);
        $this->assertSame('PMI', Certification::fromArray($entry)->issuer->en);
    }

    public function test_issuer_fallback_is_per_language(): void
    {
        $tidied = CvTextLayout::tidyDocument(['certifications' => [[
            'name' => ['ar' => 'شهادة', 'en' => 'Certificate'],
            'authority' => ['ar' => 'هيئة أ', 'en' => ''],
            'issuer' => ['ar' => 'هيئة ب', 'en' => 'PMI'],
        ]]]);

        $entry = $tidied['certifications'][0];
        $this->assertSame('هيئة أ', $entry['issuer']['ar'], 'A filled authority wins for its own language.');
        $this->assertSame('PMI', $entry['issuer']['en'], 'An empty authority falls back to the issuer for that language.');
        $this->assertSame($entry['authority'], $entry['issuer']);
    }

    public function test_authority_alone_and_issuer_alone_both_survive(): void
    {
        $authorityOnly = CvTextLayout::tidyDocument(['certifications' => [['name' => 'X', 'authority' => 'ACME']]]);
        $this->assertSame('ACME', $authorityOnly['certifications'][0]['issuer']['ar']);

        $issuerOnly = CvTextLayout::tidyDocument(['certifications' => [['name' => ['ar' => '', 'en' => 'X'], 'issuer' => ['ar' => '', 'en' => 'ACME']]]]);
        $this->assertSame('ACME', $issuerOnly['certifications'][0]['authority']['en']);
    }

    /**
     * @param  list<string>  $expectedTexts  every non-empty bullet text, in order
     */
    #[DataProvider('bulletLists')]
    public function test_null_and_malformed_bullets_never_crash_the_tidy_pass(array $bullets, array $expectedTexts): void
    {
        $tidied = CvTextLayout::tidyDocument(['experience' => [['title' => ['ar' => '', 'en' => 'Dev'], 'bullets' => $bullets]]]);

        $texts = [];
        foreach ($tidied['experience'][0]['bullets'] as $bullet) {
            if (! is_array($bullet)) {
                // Nothing to rejoin: a bullet with no text passes through untouched.
                $this->assertTrue($bullet === null || is_scalar($bullet));

                continue;
            }
            foreach (['ar', 'en'] as $language) {
                $this->assertIsString($bullet[$language]);
                if (trim($bullet[$language]) !== '') {
                    $texts[] = $bullet[$language];
                }
            }
        }
        $this->assertSame($expectedTexts, $texts);
    }

    /**
     * @return array<string, array{array<int, mixed>, list<string>}>
     */
    public static function bulletLists(): array
    {
        return [
            'only null' => [[null], []],
            'null among text' => [[null, ['ar' => '', 'en' => 'Built things'], null], ['Built things']],
            'scalars' => [[12, false], []],
            'plain string' => [['Built things', null], ['Built things']],
        ];
    }

    public function test_real_bullets_beside_a_null_bullet_are_kept_verbatim(): void
    {
        $tidied = CvTextLayout::tidyDocument(['experience' => [['bullets' => [null, ['ar' => '', 'en' => 'Built things']]]]]);

        $this->assertContains('Built things', array_column($tidied['experience'][0]['bullets'], 'en'));
    }

    // ---------------------------------------------------------------------

    /**
     * @param  list<array<string, mixed>>  $sections
     * @return array<string, mixed>
     */
    private function section(array $sections, string $key): array
    {
        foreach ($sections as $section) {
            if (($section['key'] ?? null) === $key) {
                return $section;
            }
        }
        $this->fail("No structured section '{$key}'.");
    }
}
