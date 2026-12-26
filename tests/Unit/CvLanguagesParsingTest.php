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

    public function test_overlay_replaces_form_languages_regardless_of_relative_count(): void
    {
        $cases = [
            'smaller_ai_list_cleans_noisy_form' => [
                'lang' => 'en',
                'form' => 'Alpha, Beta, Gamma, Delta, Epsilon, Zeta, Eta, Theta',
                'ai' => 'Arabic: Native | English: Fluent',
                'expected' => [['Arabic', 'Native'], ['English', 'Fluent']],
            ],
            'equal_ai_list_replaces_form' => [
                'lang' => 'ar',
                'form' => 'العربية: أم | الإنجليزية: جيد',
                'ai' => 'العربية: اللغة الأم | الإنجليزية: طليق',
                'expected' => [['العربية', 'اللغة الأم'], ['الإنجليزية', 'طليق']],
            ],
            'larger_ai_list_replaces_form' => [
                'lang' => 'en',
                'form' => 'Arabic: Native',
                'ai' => 'Arabic: Native | English: Fluent (C1) | French: Intermediate (B1)',
                'expected' => [['Arabic', 'Native'], ['English', 'Fluent (C1)'], ['French', 'Intermediate (B1)']],
            ],
        ];

        foreach ($cases as $label => $case) {
            $formPayload = [
                'full_name' => 'Nora Al-Qahtani',
                'target_job_title' => 'Product Manager',
                'language' => $case['lang'],
                'languages_input' => $case['form'],
            ];

            $doc = CvDocument::fromLegacy($formPayload, '', $case['lang']);
            $heading = $case['lang'] === 'ar' ? 'اللغات' : 'Languages';
            $markdown = "## {$heading}\n{$case['ai']}";

            $overlaid = $doc->overlayGeneratedMarkdown($markdown, $case['lang'], null, $formPayload);

            $actual = array_map(
                static fn ($item): array => [
                    $item->name->resolve($case['lang']),
                    $item->level->resolve($case['lang']),
                ],
                $overlaid->languages ?? [],
            );

            $this->assertSame($case['expected'], $actual, "Failed case: {$label}");
        }
    }

    public function test_overlay_preserves_hand_edited_document_languages_regardless_of_ai_count(): void
    {
        $formPayload = [
            'full_name' => 'Tariq Al-Otaibi',
            'target_job_title' => 'Data Engineer',
            'language' => 'en',
            'languages_input' => 'Arabic: Native',
        ];

        // Document was manually edited to differ from form_payload.
        $editedDoc = CvDocument::fromLegacy([
            ...$formPayload,
            'languages_input' => 'Arabic: Native | German: B2 | Japanese: N3',
        ], '', 'en');

        foreach (['English: Fluent', 'Arabic: Native | English: Fluent | French: B1 | Spanish: A2'] as $aiList) {
            $overlaid = $editedDoc->overlayGeneratedMarkdown("## Languages\n{$aiList}", 'en', null, $formPayload);

            $names = array_map(static fn ($item): string => $item->name->en, $overlaid->languages ?? []);
            $this->assertSame(['Arabic', 'German', 'Japanese'], $names);
        }
    }

    public function test_parser_round_trips_arbitrary_language_pairs_across_separators(): void
    {
        $pairs = [
            ['Modern Standard Arabic', 'Native'],
            ['English', 'Fluent (reading, writing)'],
            ['Brazilian Portuguese', 'Intermediate (B1)'],
        ];

        foreach ([' | ', ', ', '; ', "\n"] as $separator) {
            $formatted = implode($separator, array_map(
                static fn (array $pair): string => "{$pair[0]}: {$pair[1]}",
                $pairs,
            ));

            $parsed = LegacySectionParser::languages($formatted, 'en');
            $actual = array_map(
                static fn ($item): array => [$item->name->en, $item->level->en],
                $parsed,
            );

            $this->assertSame($pairs, $actual, "Round-trip failed for separator: {$separator}");
        }
    }

    public function test_parser_skips_letterless_symbol_and_numeric_noise(): void
    {
        $blob = "👤 | 👥 | 12345 | --- | ★ | Arabic: Native | 🛠: | English: Fluent";
        $parsed = LegacySectionParser::languages($blob, 'en');

        $this->assertCount(2, $parsed);
        foreach ($parsed as $entry) {
            $this->assertMatchesRegularExpression('/\p{L}/u', $entry->name->en);
        }
        $this->assertSame(['Arabic', 'English'], array_map(static fn ($item): string => $item->name->en, $parsed));
    }
}
