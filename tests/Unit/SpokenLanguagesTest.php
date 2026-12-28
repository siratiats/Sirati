<?php

namespace Tests\Unit;

use App\Cv\CvDocument;
use App\Cv\LanguageSkill;
use App\Cv\LegacySectionParser;
use App\Cv\LocalizedText;
use App\Cv\RegeneratedDocument;
use App\Cv\SpokenLanguages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The AI may translate or tidy a language list; it may never shorten what the user typed. */
class SpokenLanguagesTest extends TestCase
{
    /** @return list<array{0: string, 1: string}> */
    private function parsed(string $markdown, string $language): array
    {
        $body = LegacySectionParser::markdownSections($markdown)['languages'] ?? '';

        return array_map(
            static fn (LanguageSkill $l): array => [$l->name->resolve($language), $l->level->resolve($language)],
            LegacySectionParser::languages($body, $language),
        );
    }

    /** @return list<array{0: string, 1: string}> */
    private static function catalog(): array
    {
        return array_values(array_map(
            static fn (array $names): array => [$names[0], $names[1]],
            require dirname(__DIR__, 2).'/resources/cv/spoken_languages.php',
        ));
    }

    public function test_every_catalog_language_survives_an_ai_reply_that_leaves_it_out(): void
    {
        foreach (self::catalog() as [$en, $ar]) {
            foreach (['en' => $en, 'ar' => $ar] as $cvLanguage => $expected) {
                // The user may type in either language, whatever the CV's own language is.
                foreach ([$en, $ar] as $typed) {
                    $kept = $en === 'Arabic' ? 'English' : 'Arabic';
                    $result = SpokenLanguages::restoreInMarkdown("## Languages\n{$kept}: Native", "{$kept}: Native\n{$typed}", $cvLanguage);
                    $this->assertSame([[$kept, 'Native'], [$expected, '']], $this->parsed($result, $cvLanguage), "{$typed} in a CV in {$cvLanguage}");
                }
            }
        }
    }

    public function test_every_catalog_language_is_recognised_when_the_ai_translates_it(): void
    {
        foreach (self::catalog() as [$en, $ar]) {
            foreach ([[$en, $ar, 'ar'], [$ar, $en, 'en']] as [$typed, $reply, $cvLanguage]) {
                $markdown = "## Languages\n{$reply}";
                $this->assertSame($markdown, SpokenLanguages::restoreInMarkdown($markdown, $typed, $cvLanguage), "{$typed} was already there as {$reply}");
            }
        }
    }

    #[DataProvider('unchangedProvider')]
    public function test_nothing_is_added_when_nothing_is_missing(string $typed, string $ai, string $language): void
    {
        $markdown = "## Professional Summary\nText.\n\n## Languages\n{$ai}\n\n## Awards\nPrize";
        $this->assertSame($markdown, SpokenLanguages::restoreInMarkdown($markdown, $typed, $language));
    }

    public static function unchangedProvider(): array
    {
        return [
            'other spelling' => ['Farsi, Mandarin, Tagalog', 'Persian: Fluent | Chinese: Basic | Filipino: Good', 'en'],
            'Arabic spelling variants' => ['عربي، انجليزي، فرنسي', 'اللغة العربية: ممتاز | الإنجليزيه: جيد | الفرنسية: مبتدئ', 'ar'],
            'less specific' => ['Brazilian Portuguese: Fluent', 'Portuguese: Fluent', 'en'],
            'more specific' => ['Arabic', 'Modern Standard Arabic: Native', 'en'],
            'variety translated' => ['العربية المصرية: طليق', 'Egyptian Arabic: Fluent', 'en'],
            'two in one entry' => ['Arabic and English', 'Arabic: Native | English: Fluent', 'en'],
            'two in one entry, Arabic' => ['العربية والإنجليزية', 'العربية: طليق | الإنجليزية: جيد', 'ar'],
            'levels as sentences' => ['Native Arabic speaker, fluent in English', 'Arabic: Native | English: Fluent', 'en'],
            'typed twice' => ['Arabic, العربية', 'Arabic: Native', 'en'],
            'unknown name translated' => ['Hejazi dialect: Native', 'اللهجة الحجازية: طليق', 'ar'],
            'junk only' => ['streamlining audits, documentation, Skills: Excel, 👤, managed French clients', 'Arabic: Native', 'en'],
            'nothing typed' => ['', 'Arabic: Native', 'en'],
        ];
    }

    #[DataProvider('restoredProvider')]
    public function test_only_the_missing_languages_are_added_in_the_language_of_the_cv(string $typed, string $ai, string $language, array $expected): void
    {
        $markdown = "## Professional Summary\nText.\n\n## Languages\n{$ai}\n\n## Awards\nPrize";
        $result = SpokenLanguages::restoreInMarkdown($markdown, $typed, $language);

        $this->assertSame($expected, $this->parsed($result, $language));
        $this->assertStringEndsWith("\n\n## Awards\nPrize", $result);
        $this->assertSame(1, preg_match_all('/^## Languages$/m', $result));
        $this->assertSame($result, SpokenLanguages::restoreInMarkdown($result, $typed, $language), 'Running it again must change nothing.');
    }

    public static function restoredProvider(): array
    {
        return [
            'one line' => ["Turkish: Basic (A2)\nUrdu: Native", 'Urdu: Native', 'en', [['Urdu', 'Native'], ['Turkish', 'Basic (A2)']]],
            'bullets' => ['Hindi: Fluent | German: B1', "- Hindi: Fluent\n", 'en', [['Hindi', 'Fluent'], ['German', 'B1']]],
            'commas' => ['Hindi, Arabic, German', 'Hindi, Arabic', 'en', [['Hindi', ''], ['Arabic', ''], ['German', '']]],
            'Arabic form, English CV' => ['العربية: اللغة الأم | الفرنسية: متوسط', 'Arabic: Native', 'en', [['Arabic', 'Native'], ['French', 'Intermediate']]],
            'English form, Arabic CV' => ['Arabic: Native | Spanish: Fluent', 'العربية: اللغة الأم', 'ar', [['العربية', 'اللغة الأم'], ['الإسبانية', 'طليق']]],
            'second variety' => ['Modern Standard Arabic: Native | Egyptian Arabic: Fluent', 'Modern Standard Arabic: Native', 'en', [['Modern Standard Arabic', 'Native'], ['Egyptian Arabic', 'Fluent']]],
            'half of an entry' => ['Arabic and Korean', 'Arabic: Native', 'en', [['Arabic', 'Native'], ['Korean', '']]],
            'levels of several languages never mix' => ['Arabic native and Greek basic and Thai fluent', 'Arabic: Native', 'en', [['Arabic', 'Native'], ['Greek', ''], ['Thai', '']]],
            'one level for several languages' => ['Greek and Thai: Fluent', 'Arabic: Native', 'en', [['Arabic', 'Native'], ['Greek', 'Fluent'], ['Thai', 'Fluent']]],
            'sentence' => ['Native Arabic speaker, fluent in Japanese', 'Arabic: Native', 'en', [['Arabic', 'Native'], ['Japanese', 'Fluent']]],
            'unknown name with a level' => ['Arabic: Native | Klingon: Fluent', 'Arabic: Native', 'en', [['Arabic', 'Native'], ['Klingon', 'Fluent']]],
            'unknown name in a clean list' => ['Arabic, English, Klingon', 'Arabic, English', 'en', [['Arabic', ''], ['English', ''], ['Klingon', '']]],
            'real one among junk' => ["Additionally trained in healthcare operations, stakeholder communication, and analytics\n👤:\nSwahili: Fluent\naudits, documentation, and inventory workflows", 'Arabic: Native', 'en', [['Arabic', 'Native'], ['Swahili', 'Fluent']]],
        ];
    }

    public function test_a_reply_without_a_languages_section_gets_one(): void
    {
        foreach (['en' => ['Languages', 'Italian: Fluent'], 'ar' => ['اللغات', 'الإيطالية: طليق']] as $language => [$heading, $typed]) {
            $result = SpokenLanguages::restoreInMarkdown("## Education\nBSc", $typed, $language);
            $this->assertSame("## Education\nBSc\n\n## {$heading}\n{$typed}", $result);
        }
        $this->assertSame('', SpokenLanguages::restoreInMarkdown('', 'Italian', 'en'), 'An empty reply is a failure, not a CV.');
    }

    // ── Uploaded sections ───────────────────────────────────────────────────────

    #[DataProvider('salvageProvider')]
    public function test_salvage_keeps_real_languages_and_drops_everything_else(string $section, array $expected): void
    {
        $kept = SpokenLanguages::salvage($section, 'en');
        $this->assertSame($expected, $kept === null ? [] : explode("\n", $kept));
    }

    public static function salvageProvider(): array
    {
        $prose = 'Demonstrated strong commitment to continuous professional development and clinical governance, patient engagement, and cross-functional coordination.';

        return [
            'sentence after the list' => ["Arabic - Native\nEnglish - Fluent\nI use both languages daily with clients.", ['Arabic: Native', 'English: Fluent']],
            'prose around the list' => ["{$prose}\nArabic (Native)\n{$prose}\nTurkish\n{$prose}\n{$prose}", ['Arabic: Native', 'Turkish']],
            'level on its own line' => ["Arabic\nNative\nGerman\nIntermediate\n{$prose}", ['Arabic: Native', 'German: Intermediate']],
            'Arabic list' => ["العربية: اللغة الأم\nالألمانية: متوسط\nأستخدم اللغتين يوميا مع العملاء في جميع الفروع.", ['العربية: اللغة الأم', 'الألمانية: متوسط']],
            'repeated' => ["Arabic\n{$prose}\nArabic: Native", ['Arabic: Native']],
            'prose only' => [$prose, []],
            'a language name inside prose' => ['Managed French clients, supported English training programmes, Chinese suppliers', []],
        ];
    }

    // ── Bilingual documents ─────────────────────────────────────────────────────

    public function test_regeneration_pairs_translations_by_language_not_by_position(): void
    {
        $skill = static fn (string $ar, string $en, ?string $id = null): LanguageSkill => new LanguageSkill(new LocalizedText($ar, $en), new LocalizedText, $id);
        $existing = new CvDocument(languages: [$skill('الفرنسية', 'French', 'f'), $skill('العربية', 'Arabic', 'a'), $skill('الإنجليزية', 'English', 'e')]);

        foreach ([['Arabic', 'English', 'French'], ['English', 'French'], ['German', 'French', 'Arabic']] as $order) {
            $new = new CvDocument(languages: array_map(static fn (string $en): LanguageSkill => $skill('', $en), $order));
            $merged = RegeneratedDocument::keepExisting($new, $existing, 'en')->languages;
            $expected = ['Arabic' => ['العربية', 'a'], 'English' => ['الإنجليزية', 'e'], 'French' => ['الفرنسية', 'f'], 'German' => ['', null]];
            foreach ($merged as $i => $entry) {
                $this->assertSame($order[$i], $entry->name->en);
                $this->assertSame($expected[$order[$i]], [$entry->name->ar, $entry->id]);
            }
        }
    }
}
