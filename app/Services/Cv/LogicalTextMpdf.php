<?php

namespace App\Services\Cv;

use App\Support\ArabicPdfText;
use LogicException;
use Mpdf\Mpdf;
use Mpdf\Otl;
use Mpdf\Writer\BaseWriter;
use ReflectionClass;
use ReflectionProperty;

/**
 * Keep mPDF's visual glyph layout, but publish logical Unicode via PDF ActualText.
 *
 * mPDF 8.x has no ActualText hook: its bidi line boundary and content writer are
 * private services. Keep that integration here, covered by real PDF parse-back
 * tests (including wrapped lines and page breaks), rather than patching vendor.
 */
final class LogicalTextMpdf extends Mpdf
{
    private LogicalTextWriter $logicalWriter;

    private LogicalTextOtl $logicalOtl;

    public function __construct(array $config = [])
    {
        $services = self::requiredServiceProperties(new ReflectionClass(Mpdf::class));
        parent::__construct($config);

        $writerProperty = $services['writer'];
        $this->logicalWriter = new LogicalTextWriter($writerProperty->getValue($this));
        $writerProperty->setValue($this, $this->logicalWriter);

        $fontCache = $services['fontCache']->getValue($this);
        $this->logicalOtl = new LogicalTextOtl($this, $fontCache);
        $services['otl']->setValue($this, $this->logicalOtl);
    }

    /** @return array<string, ReflectionProperty> */
    private static function requiredServiceProperties(ReflectionClass $engine): array
    {
        $services = [];
        foreach (['writer', 'fontCache', 'otl'] as $name) {
            $problem = null;
            if (! $engine->hasProperty($name)) {
                $problem = 'is missing';
            } else {
                $property = $engine->getProperty($name);
                if ($property->isStatic() || $property->hasType()) {
                    $problem = 'must remain an untyped instance property';
                }
            }
            if ($problem !== null) {
                throw new LogicException('Unsupported mPDF '.Mpdf::VERSION.': service $'.$name.' '.$problem.'. Update Sirati PDF ActualText integration before exporting.');
            }
            $services[$name] = $property;
        }

        return $services;
    }

    public function Cell($w, $h = 0, $txt = '', $border = 0, $ln = 0, $align = '', $fill = 0, $link = '', $currentx = 0, $lcpaddingL = 0, $lcpaddingR = 0, $valign = 'M', $spanfill = 0, $exactWidth = false, $OTLdata = false, $textvar = 0, $lineBox = false)
    {
        $previous = $this->logicalWriter->actualText;
        $this->logicalWriter->actualText = $OTLdata['logicalText'] ?? ArabicPdfText::unshape($this->logicalOtl->unmapPuaDigits($txt));

        try {
            return parent::Cell($w, $h, $txt, $border, $ln, $align, $fill, $link, $currentx, $lcpaddingL, $lcpaddingR, $valign, $spanfill, $exactWidth, $OTLdata, $textvar, $lineBox);
        } finally {
            $this->logicalWriter->actualText = $previous;
        }
    }
}

/** @internal mPDF's line content is still logical here, before bidiReorder. */
final class LogicalTextOtl extends Otl
{
    /** @var array<string, array<string, string>> */
    private array $puaDigitMaps = [];

    /** @var array<string, string> */
    private array $mergedPuaDigits = [];

    private bool $probingPuaDigits = false;

    public function applyOTL($str, $useOTL)
    {
        $result = parent::applyOTL($str, $useOTL);

        if (
            ! $this->probingPuaDigits
            && $useOTL
            && trim((string) $str) !== ''
            && is_string($this->fontkey)
            && $this->fontkey !== ''
        ) {
            $cacheKey = $this->fontkey.'|'.(int) $useOTL;
            if (! array_key_exists($cacheKey, $this->puaDigitMaps)) {
                $map = $this->probePuaDigits($useOTL);
                $this->puaDigitMaps[$cacheKey] = $map;
                foreach ($map as $pua => $ascii) {
                    $this->mergedPuaDigits[$pua] ??= $ascii;
                }
            }
        }

        return $result;
    }

    /** @return array<string, string> */
    private function probePuaDigits($useOTL): array
    {
        $savedOtlData = $this->OTLdata;
        $this->probingPuaDigits = true;

        try {
            // Prepend an Arabic letter so fonts with script-scoped OpenType digit
            // substitutions (e.g. IBM Plex Sans Arabic) activate their Arabic lookups.
            $probed = (string) parent::applyOTL("\u{0627}0123456789", $useOTL);
        } finally {
            $this->probingPuaDigits = false;
            $this->OTLdata = $savedOtlData;
        }

        $chars = preg_split('//u', $probed, -1, PREG_SPLIT_NO_EMPTY);
        if (! is_array($chars) || count($chars) !== 11) {
            return [];
        }

        $map = [];
        for ($digit = 0; $digit <= 9; $digit++) {
            $char = $chars[$digit + 1];
            $ord = mb_ord($char, 'UTF-8');
            if ($ord >= 0xE000 && $ord <= 0xF8FF) {
                $map[$char] = (string) $digit;
            }
        }

        return $map;
    }

    public function unmapPuaDigits(string $text): string
    {
        if ($this->mergedPuaDigits === [] || $text === '') {
            return $text;
        }

        return strtr($text, $this->mergedPuaDigits);
    }

    public function bidiReorder(&$chunkorder, &$content, &$cOTLdata, $blockdir)
    {
        $logical = implode('', array_filter($content, fn ($part) => ! str_starts_with($part, Mpdf::OBJECT_IDENTIFIER)));
        // Decode the font's presentation glyphs (including PUA digit substitutions)
        // while their order is known. bidiPrepare has consumed embeddings; omit its
        // remaining display marks from ActualText. This is renderer metadata, never
        // a stored-field edit.
        $logical = $this->unmapPuaDigits($logical);
        $logical = str_replace(["\u{200E}", "\u{200F}", "\u{061C}"], '', ArabicPdfText::unshape($logical));

        parent::bidiReorder($chunkorder, $content, $cOTLdata, $blockdir);

        // A line can consist of several font/style chunks painted in visual
        // order. Publish its logical text once; the other chunks contribute no
        // replacement text. This also keeps each marked sequence on its page.
        $pending = $logical;
        foreach ($content as $index => $part) {
            if ($part === '' || str_starts_with($part, Mpdf::OBJECT_IDENTIFIER)) {
                continue;
            }
            $cOTLdata[$index]['logicalText'] = $pending;
            $pending = '';
        }
    }
}

/** @internal Delegate positioning/buffering to mPDF, including table replays. */
final class LogicalTextWriter
{
    public ?string $actualText = null;

    public function __construct(private readonly BaseWriter $writer) {}

    public function write($content, $newline = true)
    {
        if ($this->actualText !== null && (str_contains($content, ' Tj') || str_contains($content, ' TJ'))) {
            // UTF-16BE with BOM is a PDF text string, independent of the glyph
            // font's ToUnicode map. Hex encoding cannot escape the dictionary.
            $hex = bin2hex("\xFE\xFF".mb_convert_encoding($this->actualText, 'UTF-16BE', 'UTF-8'));
            $content = '/Span << /ActualText <'.$hex.'> >> BDC '.$content.' EMC';
        }

        return $this->writer->write($content, $newline);
    }

    public function __call(string $method, array $arguments)
    {
        return $this->writer->$method(...$arguments);
    }
}
