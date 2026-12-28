<?php

namespace Tests\Unit;

use App\Support\CvSourceText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Only what stands in a Languages section or after its label counts as a language the user speaks. */
class CvSourceLanguagesTest extends TestCase
{
    #[DataProvider('uploads')]
    public function test_languages_are_read_from_an_uploaded_cv(string $text, ?string $expected): void
    {
        $this->assertSame($expected, CvSourceText::spokenLanguages("Experience\nEngineer | Acme\n- Managed French clients\n\n".$text, 'en'));
    }

    public static function uploads(): array
    {
        $list = "Greek: Native\nHindi: Basic";
        $cases = [];
        foreach (['Languages', 'LANGUAGES:', '## Languages', '**Languages**', 'Language Skills', 'Spoken Languages', 'Foreign languages:', 'Skills & Languages', "\u{1F310} Languages", 'اللغات', 'المهارات اللغوية', 'اللغات والمهارات'] as $heading) {
            $cases["heading {$heading}"] = ["{$heading}\nGreek - Native\nHindi (Basic)", $list];
        }

        return $cases + [
            'label' => ['Languages: Greek (Native), Hindi (Basic)', $list],
            'bold label' => ['**Languages:** Greek (Native), Hindi (Basic)', $list],
            'bullet label' => ['- Languages: Greek (Native), Hindi (Basic)', $list],
            'Arabic label' => ['اللغات: اليونانية، الهندية', "اليونانية\nالهندية"],
            'label going on' => ["Languages: Greek (Native),\nHindi (Basic)\nFrench", $list],
            'label inside skills' => ["Skills\nLanguages: PHP, Go, Python\nTools: Docker", null],
            'next section' => ["Languages\nGreek: Native\nHindi: Basic\nInterests\nFrench\nReferences\nSpanish", $list],
            'nationality' => ["Languages\nGreek: Native\nHindi: Basic\nNationality\nTurkish", $list],
            'unknown markdown heading' => ["## Languages\nGreek: Native\nHindi: Basic\n## Cooking\nFrench", $list],
            'level on its own line' => ["Languages\nGreek\nNative\nHindi\nBasic", $list],
            'prose' => ["Languages\nGreek: Native\nI use them daily with clients.\nHindi: Basic", $list],
            'programming languages' => ["Programming Languages\nPHP: Advanced\nGo: Basic", null],
            'language teaching experience' => ["Language Teaching Experience\nFrench\nSpanish", null],
            'none' => ["Skills\nPHP", null],
        ];
    }
}
