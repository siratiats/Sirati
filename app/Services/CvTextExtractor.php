<?php

namespace App\Services;

use App\Services\I18n\ServerText;
use App\Services\Pdf\GeminiPdfExtractor;
use App\Services\Pdf\PdftotextExtractor;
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

    public function __construct(
        private readonly ?PdftotextExtractor $pdftotext = null,
        private readonly ?GeminiPdfExtractor $geminiPdf = null,
    ) {}

    public function extract(Request $request, bool $allowAiFallback = true): array
    {
        $textParts = [];
        $filename = null;
        $inputMethod = 'paste';

        if ($request->filled('resume_text')) {
            $textParts[] = (string) $request->input('resume_text');
        }

        if ($request->hasFile('resume_file')) {
            $file = $request->file('resume_file');
            $filename = Utf8Sanitizer::sanitize($file->getClientOriginalName());
            $inputMethod = $request->filled('resume_text') ? 'mixed' : 'upload';
            $guessed = $file->guessExtension();
            $extension = mb_strtolower(
                in_array($guessed, ['pdf', 'txt'], true)
                    ? $guessed
                    : ($file->getClientOriginalExtension() ?: (string) $guessed)
            );

            $textParts[] = match ($extension) {
                'pdf' => $this->extractPdf($file->getRealPath(), $allowAiFallback),
                'txt' => Utf8Sanitizer::sanitize((string) file_get_contents($file->getRealPath())),
                default => throw ValidationException::withMessages([
                    'resume_file' => ServerText::t('serverCvFileTypeUnsupported'),
                ]),
            };
        }

        $text = Utf8Sanitizer::sanitize(trim(implode("\n\n", array_filter($textParts))));

        if (mb_strlen($text) < self::MIN_LENGTH) {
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

    private function extractPdf(string $path, bool $allowAiFallback = true): string
    {
        $bestText = '';

        $pdftotext = $this->pdftotext ?? app(PdftotextExtractor::class);
        $tier1 = $pdftotext->extract($path);
        if ($tier1 !== null) {
            $bestText = $this->pickLonger($bestText, $this->normalizePdfText($tier1));
            if ($this->meaningfulLength($bestText) >= self::MIN_LENGTH) {
                return $bestText;
            }
        }

        try {
            $parserConfig = new PdfParserConfig;
            $parserConfig->setRetainImageContent(false);
            $parserConfig->setDecodeMemoryLimit(16 * 1024 * 1024);

            $raw = (new Parser([], $parserConfig))->parseFile($path)->getText();
            $bestText = $this->pickLonger($bestText, $this->normalizePdfText($raw));
            if ($this->meaningfulLength($bestText) >= self::MIN_LENGTH) {
                return $bestText;
            }
        } catch (\Throwable $e) {
            Log::warning('Smalot PdfParser extraction failed', ['error' => $e::class]);
        }

        if ($allowAiFallback) {
            $geminiPdf = $this->geminiPdf ?? app(GeminiPdfExtractor::class);
            $tier3 = $geminiPdf->extract($path);
            if ($tier3 !== null) {
                $bestText = $this->pickLonger($bestText, $this->normalizePdfText($tier3));
            }
        }

        if ($bestText === '') {
            throw ValidationException::withMessages([
                'resume_file' => ServerText::t('serverCvPdfUnreadable'),
            ]);
        }

        return $bestText;
    }

    private function normalizePdfText(string $raw): string
    {
        $sanitized = Utf8Sanitizer::sanitize($raw);

        return trim(Utf8Sanitizer::sanitize(ArabicPdfText::normalizeExtracted($sanitized)));
    }

    private function meaningfulLength(string $text): int
    {
        $compact = preg_replace('/\s+/u', '', $text);

        return mb_strlen(is_string($compact) ? $compact : $text);
    }

    private function pickLonger(string $currentBest, string $candidate): string
    {
        return $this->meaningfulLength($candidate) > $this->meaningfulLength($currentBest) ? $candidate : $currentBest;
    }
}
