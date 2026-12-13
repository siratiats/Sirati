<?php

namespace Tests\Unit;

use App\Cv\CvDocument;
use App\Cv\LegacySectionParser;
use Tests\TestCase;

class CvLanguagesParsingTest extends TestCase
{
    public function test_parses_pipe_comma_parenthesized_and_bare_language_lists(): void
    {
        $pipe = LegacySectionParser::languages('Arabic: Native | English: Fluent (C2) | French: Intermediate (B2)', 'en');
        $this->assertCount(3, $pipe);
        $this->assertSame('Arabic', $pipe[0]->name->en);
        $this->assertSame('Native', $pipe[0]->level->en);
        $this->assertSame('English', $pipe[1]->name->en);
        $this->assertSame('Fluent (C2)', $pipe[1]->level->en);

        $bare = LegacySectionParser::languages('Arabic, English, French', 'en');
        $this->assertCount(3, $bare);
        $this->assertSame(['Arabic', 'English', 'French'], array_map(
            static fn ($item) => $item->name->en,
            $bare,
        ));

        $arabicBare = LegacySectionParser::languages('العربية، الإنجليزية، الفرنسية', 'ar');
        $this->assertCount(3, $arabicBare);
        $this->assertSame(['العربية', 'الإنجليزية', 'الفرنسية'], array_map(
            static fn ($item) => $item->name->ar,
            $arabicBare,
        ));

        $parens = LegacySectionParser::languages('Arabic (Native), English (Fluent)', 'en');
        $this->assertCount(2, $parens);
        $this->assertSame('Arabic', $parens[0]->name->en);
        $this->assertSame('Native', $parens[0]->level->en);
        $this->assertSame('English', $parens[1]->name->en);
        $this->assertSame('Fluent', $parens[1]->level->en);

        $nestedComma = LegacySectionParser::languages('English: Fluent (reading, writing), Arabic: Native', 'en');
        $this->assertCount(2, $nestedComma);
        $this->assertSame('Fluent (reading, writing)', $nestedComma[0]->level->en);
        $this->assertSame('Arabic', $nestedComma[1]->name->en);
    }

    public function test_overlay_generated_markdown_replaces_form_languages_with_ai_translated_languages(): void
    {
        $formPayload = [
            'full_name' => 'Ahmad Al-Harbi',
            'target_job_title' => 'Senior Software Engineer',
            'language' => 'en',
            'languages_input' => 'العربية: اللغة الأم | الإنجليزية: طليق',
            'skills_input' => 'Flutter, Laravel',
            'experience_input' => 'Built enterprise mobile apps across Saudi Arabia for 5+ years.',
        ];

        $doc = CvDocument::fromLegacy($formPayload, '', 'en');
        $markdown = <<<'MD'
# Ahmad Al-Harbi
Senior Software Engineer

## Professional Summary
Experienced software engineer delivering scalable mobile platforms.

## Languages
Arabic: Native | English: Fluent (C2)
MD;

        $overlaid = $doc->overlayGeneratedMarkdown($markdown, 'en', null, $formPayload);

        $this->assertCount(2, $overlaid->languages);
        $this->assertSame('Arabic', $overlaid->languages[0]->name->en);
        $this->assertSame('Native', $overlaid->languages[0]->level->en);
        $this->assertSame('English', $overlaid->languages[1]->name->en);
        $this->assertSame('Fluent (C2)', $overlaid->languages[1]->level->en);
    }
}
