<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Cv\CvMarkdownRenderer;
use App\Services\Cv\LogicalTextMpdf;
use DOMDocument;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\HTMLParserMode;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\TestCase;

final class P0PdfMpdfMarkdownTest extends TestCase
{
    public function test_b30_mpdf_actual_text_emits_ascii_digits_and_zero_pua_for_arbitrary_arabic_numbers(): void
    {
        $random = new Randomizer(new Mt19937(3031));
        $cases = [
            'نسبة 35% و 2020-2024',
            'الأرقام الكاملة 0123456789 في نص عربي',
        ];
        $expectedTokens = ['35%', '2020-2024', '0123456789'];

        for ($i = 0; $i < 8; $i++) {
            $pct = $random->getInt(0, 100);
            $startYear = $random->getInt(1998, 2024);
            $endYear = $startYear + $random->getInt(1, 10);
            $phone = sprintf('05%08d', $random->getInt(0, 99_999_999));
            $cases[] = "نسبة {$pct}% خلال الفترة {$startYear}-{$endYear} هاتف {$phone}";
            $expectedTokens[] = "{$pct}%";
            $expectedTokens[] = "{$startYear}-{$endYear}";
            $expectedTokens[] = $phone;
        }

        $html = implode('', array_map(static fn (string $line): string => "<p>{$line}</p>", $cases));
        // Also cover Bold fontkey, mixed fonts on one line, and direct WriteCell path.
        $html .= '<p><strong>خبرة 12 سنة وزيادة 48% عام 2025</strong></p>';
        $html .= '<p>مهارات <span style="font-family: liberationsans;">PHP 8.4</span> ونسبة 97% في 2019-2026</p>';
        $expectedTokens = [...$expectedTokens, '12', '48%', '2025', '8.4', '97%', '2019-2026'];

        $actualTexts = $this->renderMpdfAndExtractActualTexts(
            static function (LogicalTextMpdf $mpdf) use ($html): void {
                $mpdf->WriteHTML($html, HTMLParserMode::HTML_BODY);
                $mpdf->SetFont('ibmplexsansarabic', 'B');
                $mpdf->Ln(6);
                $mpdf->WriteCell(0, 8, 'مباشر 0123456789 - 2026', 0, 1, 'R');
            },
        );
        $expectedTokens[] = '0123456789';
        $expectedTokens[] = '2026';

        $joined = implode("\n", $actualTexts);
        $this->assertNotSame('', trim($joined), 'Expected decoded /ActualText entries in mPDF artifact.');
        $this->assertDoesNotMatchRegularExpression('/[\x{E000}-\x{F8FF}]/u', $joined);

        foreach ($expectedTokens as $token) {
            $this->assertStringContainsString($token, $joined, "Missing ASCII token {$token} in PDF /ActualText.");
        }
    }

    public function test_b30_mpdf_actual_text_handles_shaped_arabic_with_digits_and_semibolds(): void
    {
        $renderer = new CvMarkdownRenderer;
        $source = "نسبة النمو 64% خلال 2018-2025 للتواصل 0551234567 عبر https://example.com/cv/2025/";
        $shaped = $renderer->shapeText($source, 'ar');

        $actualTexts = $this->renderMpdfAndExtractActualTexts(
            static function (LogicalTextMpdf $mpdf) use ($shaped): void {
                $mpdf->WriteHTML('<p>'.htmlspecialchars($shaped, ENT_QUOTES | ENT_HTML5, 'UTF-8').'</p>', HTMLParserMode::HTML_BODY);
            },
            includeSemiBold: true,
        );

        $joined = implode("\n", $actualTexts);
        $this->assertNotSame('', trim($joined));
        $this->assertDoesNotMatchRegularExpression('/[\x{E000}-\x{F8FF}]/u', $joined);
        foreach (['64%', '2018-2025', '0551234567', 'https://example.com/cv/2025/'] as $expected) {
            $this->assertStringContainsString($expected, $joined);
        }
    }

    public function test_b31_urls_balance_parens_and_keep_trailing_slash_inside_ltr_embedding(): void
    {
        $renderer = new CvMarkdownRenderer;
        $lrm = "\u{200E}";
        $lre = "\u{202A}";
        $pdf = "\u{202C}";

        $cases = [
            // Unbalanced closing parens stay outside the LTR embedding.
            'الرابط (https://example.com) هنا' => "({$lrm}{$lre}https://example.com{$pdf})",
            'الرابط ((https://example.com/docs)) هنا' => "(({$lrm}{$lre}https://example.com/docs{$pdf}))",
            'الرابط (https://example.com). هنا' => "({$lrm}{$lre}https://example.com{$pdf}).",
            'الرابط (https://example.com/path/)، هنا' => "({$lrm}{$lre}https://example.com/path/{$pdf})،",
            // Balanced closing parens stay inside the LTR embedding.
            'الرابط https://en.wikipedia.org/wiki/Foo_(bar) هنا' => "{$lrm}{$lre}https://en.wikipedia.org/wiki/Foo_(bar){$pdf}",
            'الرابط (https://en.wikipedia.org/wiki/Foo_(bar)) هنا' => "({$lrm}{$lre}https://en.wikipedia.org/wiki/Foo_(bar){$pdf})",
            'الرابط https://example.com/a_(1)_(2) هنا' => "{$lrm}{$lre}https://example.com/a_(1)_(2){$pdf}",
            'الرابط (https://example.com/a_(1)_(2))).' => "({$lrm}{$lre}https://example.com/a_(1)_(2){$pdf})).",
            // Trailing slashes stay inside URL LTR embeddings, but punctuation trims outside.
            'الرابط https://example.com/path/ هنا' => "{$lrm}{$lre}https://example.com/path/{$pdf}",
            'الرابط https://example.com/path/. هنا' => "{$lrm}{$lre}https://example.com/path/{$pdf}.",
            'الرابط https://example.com/path/، هنا' => "{$lrm}{$lre}https://example.com/path/{$pdf}،",
            // Non-URL Latin tokens keep trimming trailing slash as before.
            'استخدام API/ هنا' => "{$lrm}{$lre}API{$pdf}/",
        ];

        foreach ($cases as $input => $expectedFragment) {
            $shaped = $renderer->shapeText($input, 'ar');
            $this->assertStringContainsString($expectedFragment, $shaped, "Failed URL shaping for: {$input}");
            // Idempotent under repeated shaping.
            $this->assertSame($shaped, $renderer->shapeText($shaped, 'ar'), "Non-idempotent shaping for: {$input}");
        }

        // Invariant across arbitrary URL hosts, paths, and paren nesting depths.
        $random = new Randomizer(new Mt19937(3101));
        for ($i = 0; $i < 10; $i++) {
            $slug = 'item'.$random->getInt(10, 999);
            $wrapDepth = $random->getInt(1, 3);
            $trailingSlash = $random->getInt(0, 1) === 1 ? '/' : '';
            $hasBalanced = $random->getInt(0, 1) === 1;
            $url = "https://site{$i}.example/p/{$slug}".($hasBalanced ? '_(v2)' : '').$trailingSlash;
            $input = 'رابط '.str_repeat('(', $wrapDepth).$url.str_repeat(')', $wrapDepth).' نهاية';
            $shaped = $renderer->shapeText($input, 'ar');

            $this->assertStringContainsString(
                str_repeat('(', $wrapDepth)."{$lrm}{$lre}{$url}{$pdf}".str_repeat(')', $wrapDepth),
                $shaped,
                "URL invariant failed for {$url} depth={$wrapDepth}",
            );
        }
    }

    public function test_b31_strips_full_bidi_control_range_and_preserves_arabic_logical_order(): void
    {
        $renderer = new CvMarkdownRenderer;
        $controlPairs = [
            'LRE+PDF' => ["\u{202A}", "\u{202C}"],
            'RLE+PDF' => ["\u{202B}", "\u{202C}"],
            'LRO+PDF' => ["\u{202D}", "\u{202C}"],
            'RLO+PDF' => ["\u{202E}", "\u{202C}"],
            'LRI+PDI' => ["\u{2066}", "\u{2069}"],
            'RLI+PDI' => ["\u{2067}", "\u{2069}"],
            'FSI+PDI' => ["\u{2068}", "\u{2069}"],
        ];

        foreach ($controlPairs as $label => [$open, $close]) {
            $input = "نص مع {$open}عربي{$close} و Laravel في الرياض";
            $shaped = $renderer->shapeText($input, 'ar');

            $this->assertDoesNotMatchRegularExpression('/[\x{202B}\x{202D}\x{202E}\x{2066}-\x{2069}]/u', $shaped, "{$label} left stray control");
            $this->assertStringContainsString('نص مع عربي و ', $shaped, "{$label} broke Arabic logical order");
            $this->assertStringContainsString("\u{200E}\u{202A}Laravel\u{202C}", $shaped, "{$label} failed to isolate Latin run");
            $this->assertSame(
                substr_count($shaped, "\u{202A}"),
                substr_count($shaped, "\u{202C}"),
                "{$label} produced unbalanced LRE/PDF",
            );

            // Also verify preparePdfHtml() on raw fragment with no meta charset.
            $rawHtml = "<p>{$input}</p>";
            $prepared = $renderer->preparePdfHtml($rawHtml, 'ar');
            $decoded = html_entity_decode($prepared, ENT_QUOTES | ENT_HTML5, 'UTF-8');

            $this->assertStringNotContainsString('&Ugrave;', $prepared, "{$label} mojibaked Arabic");
            $this->assertStringNotContainsString('<?xml', $prepared, "{$label} leaked XML processing instruction");
            $this->assertDoesNotMatchRegularExpression('/[\x{202B}\x{202D}\x{202E}\x{2066}-\x{2069}]/u', $decoded, "{$label} left stray control in HTML");
            $this->assertStringContainsString('نص مع عربي و ', $decoded, "{$label} broke Arabic order in HTML");
            $this->assertSame($prepared, $renderer->preparePdfHtml($prepared, 'ar'), "{$label} preparePdfHtml not idempotent");
        }
    }

    public function test_b31_prepare_pdf_html_utf8_round_trips_fragments_and_full_documents(): void
    {
        $renderer = new CvMarkdownRenderer;
        $arabicText = 'مهندس برمجيات أول في الرياض — خبرة Laravel بنسبة 45% (https://example.com/cv/)';

        $inputs = [
            'fragment' => "<p>{$arabicText}</p>",
            'html_no_meta' => "<html><body><p>{$arabicText}</p></body></html>",
            'html_with_meta' => "<html><head><meta charset=\"UTF-8\"></head><body><p>{$arabicText}</p></body></html>",
            'doctype_with_meta' => "<!DOCTYPE html><html><head><meta charset=\"UTF-8\"></head><body><p>{$arabicText}</p></body></html>",
        ];

        foreach ($inputs as $name => $html) {
            $prepared = $renderer->preparePdfHtml($html, 'ar');
            $this->assertStringNotContainsString('<?xml', $prepared, "{$name} leaked XML PI");
            $this->assertStringNotContainsString('&Ugrave;', $prepared, "{$name} mojibaked Arabic");
            $this->assertSame($prepared, $renderer->preparePdfHtml($prepared, 'ar'), "{$name} not idempotent");

            $document = new DOMDocument;
            $previous = libxml_use_internal_errors(true);
            try {
                $document->loadHTML($prepared);
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
            }

            $paragraph = $document->getElementsByTagName('p')->item(0);
            $this->assertNotNull($paragraph, "{$name} missing <p>");
            $this->assertSame($renderer->shapeText($arabicText, 'ar'), $paragraph->textContent, "{$name} corrupted text");
        }
    }

    /**
     * @param  callable(LogicalTextMpdf): void  $render
     * @return list<string>
     */
    private function renderMpdfAndExtractActualTexts(callable $render, bool $includeSemiBold = false): array
    {
        $tempDir = sys_get_temp_dir().'/sirati-mpdf-b30-'.bin2hex(random_bytes(6));
        mkdir($tempDir.'/ttfontdata', 0750, true);

        try {
            $fontDirs = (new ConfigVariables)->getDefaults()['fontDir'];
            $fontDirs[] = base_path('resources/fonts/ibm-plex-sans-arabic');
            $fontDirs[] = base_path('resources/fonts/liberation-sans');

            $fontData = (new FontVariables)->getDefaults()['fontdata'];
            $fontData['ibmplexsansarabic'] = [
                'R' => 'IBMPlexSansArabic-Regular.ttf',
                'B' => 'IBMPlexSansArabic-Bold.ttf',
                'useOTL' => 0xFE,
                'useKashida' => 75,
            ];
            if ($includeSemiBold) {
                $fontData['ibmplexsansarabic']['SB'] = 'IBMPlexSansArabic-SemiBold.ttf';
            }
            $fontData['liberationsans'] = [
                'R' => 'LiberationSans-Regular.ttf',
                'B' => 'LiberationSans-Bold.ttf',
                'I' => 'LiberationSans-Italic.ttf',
                'BI' => 'LiberationSans-BoldItalic.ttf',
            ];

            $mpdf = new LogicalTextMpdf([
                'mode' => 'utf-8',
                'format' => 'A4',
                'tempDir' => $tempDir,
                'fontDir' => $fontDirs,
                'fontdata' => $fontData,
                'default_font' => 'ibmplexsansarabic',
            ]);
            $mpdf->SetDirectionality('rtl');

            $render($mpdf);

            $pdfBytes = (string) $mpdf->Output('', 'S');
            $this->assertStringStartsWith('%PDF-', $pdfBytes);

            return $this->extractActualTexts($pdfBytes);
        } finally {
            $this->removeDirectory($tempDir);
        }
    }

    /** @return list<string> */
    private function extractActualTexts(string $pdfBytes): array
    {
        $actualTexts = [];
        if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdfBytes, $streamMatches)) {
            foreach ($streamMatches[1] as $rawStream) {
                $decoded = @gzuncompress($rawStream);
                if ($decoded === false) {
                    $decoded = $rawStream;
                }
                if (preg_match_all('/\/ActualText\s*<([0-9A-Fa-f]+)>/s', $decoded, $actualMatches)) {
                    foreach ($actualMatches[1] as $hex) {
                        $bin = hex2bin($hex);
                        if ($bin === false) {
                            continue;
                        }
                        if (str_starts_with($bin, "\xFE\xFF")) {
                            $bin = substr($bin, 2);
                        }
                        $actualTexts[] = mb_convert_encoding($bin, 'UTF-8', 'UTF-16BE');
                    }
                }
            }
        }

        return $actualTexts;
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir.'/'.$item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
