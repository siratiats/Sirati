<?php

namespace App\Services;

use App\Services\I18n\ServerText;
use App\Services\Pdf\DocxTextExtractor;
use App\Services\Pdf\GeminiPdfExtractor;
use App\Services\Pdf\PdftotextExtractor;
use App\Services\Pdf\TesseractPdfExtractor;
use App\Support\ArabicPdfText;
use App\Support\Utf8Sanitizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Smalot\PdfParser\Config as PdfParserConfig;
use Smalot\PdfParser\Parser;

class CvTextExtractor
{
    private const MIN_LENGTH = 80;

    private const MAX_EXTRACTED_CHARS = 50_000;

    private const MAX_PDF_PAGES = 15;

    public function __construct(
        private readonly ?PdftotextExtractor $pdftotext = null,
        private readonly ?GeminiPdfExtractor $geminiPdf = null,
        private readonly ?DocxTextExtractor $docxExtractor = null,
        private readonly ?TesseractPdfExtractor $tesseractPdf = null,
    ) {}

    public function extract(Request $request, bool $allowAiFallback = true): array
    {
        $startedAt = hrtime(true);
        $textParts = [];
        $filename = null;
        $inputMethod = 'paste';
        $extension = 'paste';
        $methodUsed = 'paste';
        $pages = null;

        if ($request->filled('resume_text')) {
            $textParts[] = (string) $request->input('resume_text');
        }

        if ($request->hasFile('resume_file')) {
            $file = $request->file('resume_file');
            $filename = Utf8Sanitizer::sanitize($file->getClientOriginalName());
            $inputMethod = $request->filled('resume_text') ? 'mixed' : 'upload';
            $guessed = $file->guessExtension();
            $clientExt = mb_strtolower((string) $file->getClientOriginalExtension());
            $extension = mb_strtolower(
                in_array($guessed, ['pdf', 'txt', 'docx'], true)
                    ? $guessed
                    : ($clientExt !== '' ? $clientExt : (string) $guessed)
            );
            // Zip-based DOCX files are frequently guessed as `zip` by MIME sniffers.
            if ($extension === 'zip' && $clientExt === 'docx') {
                $extension = 'docx';
            }

            $realPath = (string) $file->getRealPath();

            if ($extension === 'pdf') {
                [$pdfText, $methodUsed, $pages] = $this->extractPdf($realPath, $allowAiFallback);
                $textParts[] = $pdfText;
            } elseif ($extension === 'docx') {
                $docx = $this->docxExtractor ?? app(DocxTextExtractor::class);
                $extracted = $docx->extract($realPath);
                $methodUsed = 'docx';
                if ($extracted === null) {
                    throw ValidationException::withMessages([
                        'resume_file' => ServerText::t('serverCvPdfUnreadable'),
                    ]);
                }
                $textParts[] = $extracted;
            } elseif ($extension === 'txt') {
                $methodUsed = 'txt';
                $rawTxt = (string) file_get_contents($realPath, false, null, 0, self::MAX_EXTRACTED_CHARS * 4);
                $txt = $this->decodeTxtUpload($rawTxt);
                // Fail closed: a legacy-codepage (e.g. Windows-1256 Arabic) or mangled "??????" file
                // must not be accepted as a CV. Short files keep the dedicated "too short" error below.
                if ($txt === null
                    || ($this->meaningfulLength($txt) >= self::MIN_LENGTH && ! $this->hasReadableQuality($txt))) {
                    throw ValidationException::withMessages([
                        'resume_file' => ServerText::t('serverCvPdfUnreadable'),
                    ]);
                }
                $textParts[] = Utf8Sanitizer::sanitize($txt);
            } else {
                throw ValidationException::withMessages([
                    'resume_file' => ServerText::t('serverCvFileTypeUnsupported'),
                ]);
            }
        }

        $text = Utf8Sanitizer::sanitize(trim(implode("\n\n", array_filter($textParts))));
        if (mb_strlen($text, 'UTF-8') > self::MAX_EXTRACTED_CHARS) {
            $text = mb_substr($text, 0, self::MAX_EXTRACTED_CHARS, 'UTF-8');
        }

        $durationMs = (int) max(0, round((hrtime(true) - $startedAt) / 1_000_000));

        // Zero-PII extraction telemetry for tuning quality gates and OCR ROI.
        Log::info('cv.extract.completed', [
            'extension' => $extension,
            'method' => $methodUsed,
            'chars' => mb_strlen($text, 'UTF-8'),
            'arabic_ratio' => $this->arabicLetterRatio($text),
            'pages' => $pages,
            'duration_ms' => $durationMs,
        ]);

        if (mb_strlen($text, 'UTF-8') < self::MIN_LENGTH) {
            throw ValidationException::withMessages([
                'resume_text' => ServerText::t('serverCvTextTooShort', ['min' => self::MIN_LENGTH]),
            ]);
        }

        return [
            'text' => $text,
            'filename' => $filename,
            'input_method' => $inputMethod,
        ];
    }

    /**
     * Decode an uploaded .txt as UTF-8 (BOM-stripped; UTF-16 BOM files converted). Returns null when
     * the bytes are not valid text in a supported encoding (e.g. Windows-1256), instead of guessing.
     */
    private function decodeTxtUpload(string $raw): ?string
    {
        if (str_starts_with($raw, "\xFF\xFE") || str_starts_with($raw, "\xFE\xFF")) {
            $converted = @mb_convert_encoding(substr($raw, 2), 'UTF-8', str_starts_with($raw, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE');

            return is_string($converted) && mb_check_encoding($converted, 'UTF-8') ? $converted : null;
        }

        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }

        if (mb_check_encoding($raw, 'UTF-8')) {
            return $raw;
        }

        // The read is byte-capped, so it may end mid-character: tolerate up to 3 cut trailing bytes.
        $wasCapped = strlen($raw) >= self::MAX_EXTRACTED_CHARS * 4 - 3;
        for ($cut = 1; $wasCapped && $cut <= 3 && $cut < strlen($raw); $cut++) {
            $head = substr($raw, 0, -$cut);
            if (mb_check_encoding($head, 'UTF-8')) {
                return $head;
            }
        }

        return null;
    }

    /**
     * @return array{0: string, 1: string, 2: int|null}
     */
    private function extractPdf(string $path, bool $allowAiFallback = true): array
    {
        $pdftotext = $this->pdftotext ?? app(PdftotextExtractor::class);

        // Fast (~10ms) preflight via pdfinfo: catch encrypted or oversized PDFs before OCR/LLM spend.
        $preflight = $pdftotext->preflight($path);
        if ($preflight['encrypted']) {
            throw ValidationException::withMessages([
                'resume_file' => ServerText::t('serverCvPdfUnreadable'),
            ]);
        }
        $pages = $preflight['pages'];
        if ($pages !== null && $pages > self::MAX_PDF_PAGES) {
            throw ValidationException::withMessages([
                'resume_file' => ServerText::t('serverCvPdfUnreadable'),
            ]);
        }

        $bestReadable = '';
        $bestReadableMethod = 'none';
        $bestPartial = '';
        $bestPartialMethod = 'none';

        // Tier 1: Fast native Poppler pdftotext (~20-150ms).
        $tier1 = $pdftotext->extract($path);
        if ($tier1 !== null) {
            $normalized = $this->normalizePdfText($tier1);
            if ($this->hasReadableQuality($normalized)) {
                return [$normalized, 'pdftotext', $pages];
            }
            if ($this->meaningfulLength($normalized) > $this->meaningfulLength($bestPartial)) {
                $bestPartial = $normalized;
                $bestPartialMethod = 'pdftotext_partial';
            }
        }

        // Tier 2: Pure-PHP Smalot\PdfParser ONLY when native pdftotext binary is unavailable
        // (avoids 150-300MB RAM spikes on complex Canva/scanned PDFs on the Linux VPS).
        if (! $pdftotext->wasBinaryAvailable()) {
            try {
                $parserConfig = new PdfParserConfig;
                $parserConfig->setRetainImageContent(false);
                $parserConfig->setDecodeMemoryLimit(16 * 1024 * 1024);

                $raw = (new Parser([], $parserConfig))->parseFile($path)->getText();
                $normalized = $this->normalizePdfText($raw);
                if ($this->hasReadableQuality($normalized)) {
                    return [$normalized, 'smalot', $pages];
                }
                if ($this->meaningfulLength($normalized) > $this->meaningfulLength($bestPartial)) {
                    $bestPartial = $normalized;
                    $bestPartialMethod = 'smalot_partial';
                }
            } catch (\Throwable $e) {
                Log::warning('Smalot PdfParser extraction failed', ['error' => $e::class]);
            }
        }

        // Tier 3: Gemini Vision PDF extraction (best quality for Arabic Canva/scanned CVs).
        if ($allowAiFallback) {
            $geminiPdf = $this->geminiPdf ?? app(GeminiPdfExtractor::class);
            $tier3 = $geminiPdf->extract($path);
            if ($tier3 !== null) {
                $normalized = $this->normalizePdfText($tier3);
                if ($this->hasReadableQuality($normalized)) {
                    return [$normalized, 'gemini_pdf', $pages];
                }
                if ($this->meaningfulLength($normalized) > $this->meaningfulLength($bestPartial)) {
                    $bestPartial = $normalized;
                    $bestPartialMethod = 'gemini_pdf_partial';
                }
            }
        }

        // Tier 4: Resource-bounded local Tesseract OCR (OMP_THREAD_LIMIT=1, Redis semaphore=1).
        $tesseract = $this->tesseractPdf ?? app(TesseractPdfExtractor::class);
        $tier4 = $tesseract->extract($path);
        if ($tier4 !== null) {
            $normalized = $this->normalizePdfText($tier4);
            if ($this->hasReadableQuality($normalized)) {
                $bestReadable = $normalized;
                $bestReadableMethod = 'tesseract_ocr';
            } elseif ($this->meaningfulLength($normalized) > $this->meaningfulLength($bestPartial)) {
                $bestPartial = $normalized;
                $bestPartialMethod = 'tesseract_ocr_partial';
            }
        }

        if ($bestReadable !== '') {
            return [$bestReadable, $bestReadableMethod, $pages];
        }

        // Reject pure mojibake / garbled partial layers instead of passing them as valid CVs.
        if ($bestPartial === '' || ! $this->hasReadableQuality($bestPartial)) {
            throw ValidationException::withMessages([
                'resume_file' => ServerText::t('serverCvPdfUnreadable'),
            ]);
        }

        return [$bestPartial, $bestPartialMethod, $pages];
    }

    private function normalizePdfText(string $raw): string
    {
        $sanitized = Utf8Sanitizer::sanitize($raw);

        return trim(Utf8Sanitizer::sanitize(ArabicPdfText::normalizeExtracted($sanitized)));
    }

    /**
     * Verifies extracted text is actually readable (not just >= 80 chars of
     * replacement glyphs, Private-Use-Area mojibake, or broken space-per-glyph
     * Arabic output from Canva/Illustrator exports).
     */
    private function hasReadableQuality(string $text): bool
    {
        $compactLen = $this->meaningfulLength($text);
        if ($compactLen < self::MIN_LENGTH) {
            return false;
        }

        // Require actual Unicode letters (prevents decorative borders/symbols from skipping OCR).
        $letterCount = preg_match_all('/\p{L}/u', $text);
        if ($letterCount === false || $letterCount < 30) {
            return false;
        }

        // Reject high mojibake / replacement / PUA glyph ratios (> 12%).
        $garbledCount = preg_match_all('/[\x{FFFD}\x{E000}-\x{F8FF}]/u', $text);
        if ($garbledCount !== false && ($garbledCount / $compactLen) > 0.12) {
            return false;
        }

        // Reject broken space-per-glyph extraction (e.g. "ا ل خ ب ر ة") where > 55%
        // of tokens are single-character fragments.
        $tokens = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($tokens) >= 20) {
            $singleCharTokens = 0;
            foreach ($tokens as $tok) {
                if (mb_strlen($tok, 'UTF-8') === 1 && preg_match('/[\p{L}]/u', $tok) === 1) {
                    $singleCharTokens++;
                }
            }
            if (($singleCharTokens / count($tokens)) > 0.55) {
                return false;
            }
        }

        return true;
    }

    private function arabicLetterRatio(string $text): float
    {
        $letters = preg_match_all('/\p{L}/u', $text);
        if ($letters === false || $letters === 0) {
            return 0.0;
        }
        $arabic = preg_match_all('/\p{Arabic}/u', $text);

        return round(($arabic ?: 0) / $letters, 2);
    }

    private function meaningfulLength(string $text): int
    {
        $compact = preg_replace('/\s+/u', '', $text);

        return mb_strlen(is_string($compact) ? $compact : $text, 'UTF-8');
    }

    private function pickLonger(string $currentBest, string $candidate): string
    {
        return $this->meaningfulLength($candidate) > $this->meaningfulLength($currentBest) ? $candidate : $currentBest;
    }
}
