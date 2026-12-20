<?php

namespace App\Services\Cv;

use App\Cv\LegacySectionParser;
use App\Cv\ResolvedCvDocument;
use App\Models\CvTemplate;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class TypstCvPdfRenderer
{
    /**
     * Supported Sirati CV template slugs with distinct typographic profiles.
     *
     * @var array<string, array<string, mixed>>
     */
    public const TEMPLATE_PROFILES = [
        'ats-classic-professional' => [
            'primary_color' => '#1f3864',
            'accent_color' => '#1f3864',
            'text_color' => '#000000',
            'muted_color' => '#3f3f3f',
            'rule_color' => '#1f3864',
            'divider_color' => '#bfbfbf',
            'header_layout' => 'centered_classic',
            'section_style' => 'underlined',
            'contact_separator' => ' • ',
            'margin_x' => '12.4mm',
            'margin_y' => '12mm',
            'font_size' => 10.0,
            'name_size' => 18.0,
            'section_title_size' => 10.5,
            'section_gap' => '12pt',
            'entry_gap' => '9.5pt',
            'leading' => '0.60em',
            'uppercase_name' => true,
            'uppercase_sections' => true,
        ],
        'ats-modern-minimalist' => [
            'primary_color' => '#0f766e',
            'accent_color' => '#0d9488',
            'text_color' => '#111827',
            'muted_color' => '#4b5563',
            'rule_color' => '#0f766e',
            'divider_color' => '#d1d5db',
            'header_layout' => 'minimal_start',
            'section_style' => 'minimal_hairline',
            'contact_separator' => '  |  ',
            'margin_x' => '15mm',
            'margin_y' => '14.5mm',
            'font_size' => 10.0,
            'name_size' => 20.0,
            'section_title_size' => 10.5,
            'section_gap' => '13.5pt',
            'entry_gap' => '10pt',
            'leading' => '0.72em',
            'uppercase_name' => false,
            'uppercase_sections' => true,
        ],
        'ats-executive-compact' => [
            'primary_color' => '#1e293b',
            'accent_color' => '#334155',
            'text_color' => '#0f172a',
            'muted_color' => '#475569',
            'rule_color' => '#1e293b',
            'divider_color' => '#94a3b8',
            'header_layout' => 'executive_framed',
            'section_style' => 'executive_band',
            'contact_separator' => ' · ',
            'margin_x' => '10.5mm',
            'margin_y' => '10mm',
            'font_size' => 9.4,
            'name_size' => 16.5,
            'section_title_size' => 10.0,
            'section_gap' => '9.5pt',
            'entry_gap' => '7pt',
            'leading' => '0.52em',
            'uppercase_name' => true,
            'uppercase_sections' => true,
        ],
        'ats-technical-split' => [
            'primary_color' => '#1d4ed8',
            'accent_color' => '#1e40af',
            'text_color' => '#111827',
            'muted_color' => '#374151',
            'rule_color' => '#1d4ed8',
            'divider_color' => '#cbd5e1',
            'header_layout' => 'split_two_column',
            'section_style' => 'technical_rule',
            'contact_separator' => ' | ',
            'margin_x' => '12mm',
            'margin_y' => '11.5mm',
            'font_size' => 9.8,
            'name_size' => 17.5,
            'section_title_size' => 10.2,
            'section_gap' => '12pt',
            'entry_gap' => '9pt',
            'leading' => '0.58em',
            'uppercase_name' => false,
            'uppercase_sections' => true,
        ],
        'ats-creative-accent' => [
            'primary_color' => '#5b21b6',
            'accent_color' => '#6d28d9',
            'text_color' => '#18181b',
            'muted_color' => '#52525b',
            'rule_color' => '#5b21b6',
            'divider_color' => '#d4d4d8',
            'header_layout' => 'accent_sidebar_bar',
            'section_style' => 'accent_side_stroke',
            'contact_separator' => ' • ',
            'margin_x' => '13.5mm',
            'margin_y' => '13mm',
            'font_size' => 10.0,
            'name_size' => 19.0,
            'section_title_size' => 10.8,
            'section_gap' => '12.5pt',
            'entry_gap' => '9.5pt',
            'leading' => '0.64em',
            'uppercase_name' => false,
            'uppercase_sections' => false,
        ],
        'ats-corporate-formal' => [
            'primary_color' => '#111827',
            'accent_color' => '#1f2937',
            'text_color' => '#000000',
            'muted_color' => '#374151',
            'rule_color' => '#111827',
            'divider_color' => '#9ca3af',
            'header_layout' => 'corporate_formal',
            'section_style' => 'corporate_boxed',
            'contact_separator' => '  |  ',
            'margin_x' => '14mm',
            'margin_y' => '13.5mm',
            'font_size' => 10.0,
            'name_size' => 18.5,
            'section_title_size' => 10.5,
            'section_gap' => '12.5pt',
            'entry_gap' => '9.5pt',
            'leading' => '0.64em',
            'uppercase_name' => true,
            'uppercase_sections' => true,
        ],
    ];

    /**
     * Memoized binary resolution results keyed by configured binary string.
     *
     * @var array<string, string|false>
     */
    private static array $resolvedBinaryCache = [];

    /**
     * Check whether Typst rendering is enabled and the configured binary exists.
     */
    public static function isAvailable(): bool
    {
        if (! filter_var(config('services.typst.enabled', true), FILTER_VALIDATE_BOOL)) {
            return false;
        }

        return self::resolveBinary() !== false;
    }

    /**
     * Reset the memoized binary check (intended for tests changing services.typst.binary).
     */
    public static function clearAvailabilityCache(): void
    {
        self::$resolvedBinaryCache = [];
    }

    /**
     * Resolve and memoize the executable path for the configured Typst binary.
     */
    public static function resolveBinary(): string|false
    {
        $binary = trim((string) config('services.typst.binary', 'typst'));
        if ($binary === '') {
            return false;
        }

        if (array_key_exists($binary, self::$resolvedBinaryCache)) {
            return self::$resolvedBinaryCache[$binary];
        }

        if (str_contains($binary, '/') || str_contains($binary, '\\')) {
            $exists = @is_file($binary) && ('\\' === DIRECTORY_SEPARATOR || @is_executable($binary));

            return self::$resolvedBinaryCache[$binary] = $exists ? $binary : false;
        }

        $found = (new ExecutableFinder)->find($binary);

        return self::$resolvedBinaryCache[$binary] = ($found !== null && $found !== '') ? $found : false;
    }

    /**
     * Render a ResolvedCvDocument into PDF bytes via Typst.
     *
     * @param  list<array<string, mixed>>|null  $arrangedSections
     */
    public function renderPdf(
        ResolvedCvDocument $document,
        string|CvTemplate $template = 'ats-classic-professional',
        ?string $language = null,
        bool $watermark = false,
        ?array $arrangedSections = null,
        ?string $avatarPath = null,
    ): string {
        $safeAvatar = $this->resolveSafeAvatar($avatarPath);

        $typstSource = $this->renderTypstSource(
            document: $document,
            template: $template,
            language: $language,
            watermark: $watermark,
            arrangedSections: $arrangedSections,
            avatarPath: $safeAvatar !== null ? $safeAvatar['path'] : null,
        );

        return $this->compileTypstToPdf(
            typstSource: $typstSource,
            avatarPath: $safeAvatar !== null ? $safeAvatar['path'] : null,
        );
    }

    /**
     * Build Typst (.typ) source for a CV document, template profile, language, and watermark flag.
     *
     * @param  list<array<string, mixed>>|null  $arrangedSections
     */
    public function renderTypstSource(
        ResolvedCvDocument $document,
        string|CvTemplate $template = 'ats-classic-professional',
        ?string $language = null,
        bool $watermark = false,
        ?array $arrangedSections = null,
        ?string $avatarPath = null,
    ): string {
        $lang = ($language ?? $document->language) === 'en' ? 'en' : 'ar';
        $isRtl = $lang === 'ar';
        $startSide = $isRtl ? 'right' : 'left';
        $endSide = $isRtl ? 'left' : 'right';

        $slug = $template instanceof CvTemplate ? $template->slug : trim($template);
        $profile = $this->resolveProfile($slug, $template instanceof CvTemplate ? $template : null);
        $safeAvatar = $this->resolveSafeAvatar($avatarPath);
        $avatarFilename = $safeAvatar !== null ? $safeAvatar['filename'] : null;

        $docTitle = trim($document->fullName.($document->headline !== '' ? ' - '.$document->headline : ''));
        $docTitleLiteral = $this->escapeTypstString($docTitle !== '' ? $docTitle : 'Curriculum Vitae');
        $docAuthorLiteral = $this->escapeTypstString($document->fullName !== '' ? $document->fullName : 'Siratie User');

        $lines = [];
        $lines[] = '// Siratie Typst CV Renderer — template: '.$this->sanitizeSlugComment($slug);
        $lines[] = '#set document(title: "'.$docTitleLiteral.'", author: "'.$docAuthorLiteral.'")';

        $backgroundExpr = $watermark
            ? ', background: '.$this->watermarkExpression($lang)
            : '';

        $lines[] = sprintf(
            '#set page(paper: "a4", margin: (x: %s, y: %s)%s)',
            $profile['margin_x'],
            $profile['margin_y'],
            $backgroundExpr,
        );

        if ($isRtl) {
            $lines[] = '#set text(lang: "ar", dir: rtl, font: ("IBM Plex Sans Arabic", "Amiri", "Noto Naskh Arabic", "DejaVu Sans"))';
        } else {
            $lines[] = '#set text(lang: "en", dir: ltr, font: ("Liberation Sans", "IBM Plex Sans Arabic", "DejaVu Sans"))';
        }

        $lines[] = sprintf(
            '#set text(size: %spt, fill: rgb("%s"), hyphenate: false)',
            $this->formatNumber((float) $profile['font_size']),
            $profile['text_color'],
        );
        $lines[] = sprintf('#set par(leading: %s, spacing: 0.55em, justify: false)', $profile['leading']);
        $lines[] = '#set list(indent: 8pt, body-indent: 5pt, spacing: 3.5pt)';
        $lines[] = '';

        $lines[] = $this->renderHeader($document, $profile, $lang, $isRtl, $startSide, $endSide, $avatarFilename);
        $lines[] = '';

        $sections = $arrangedSections ?? $this->resolveSections($document, $lang);
        foreach ($sections as $section) {
            $renderedSection = $this->renderSection($section, $profile, $lang, $isRtl, $startSide, $endSide);
            if ($renderedSection !== '') {
                $lines[] = $renderedSection;
                $lines[] = '';
            }
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * Compile Typst markup to PDF bytes in a sandboxed --root directory.
     */
    public function compileTypstToPdf(string $typstSource, ?string $avatarPath = null): string
    {
        if (! filter_var(config('services.typst.enabled', true), FILTER_VALIDATE_BOOL)) {
            throw new RuntimeException('Typst PDF rendering is disabled via configuration.');
        }

        $executable = self::resolveBinary();
        if ($executable === false) {
            throw new RuntimeException('Typst binary is not available.');
        }

        $sandboxDir = $this->createEmptySandboxDirectory();
        $timeout = max(0.5, (float) config('services.typst.timeout', 5));

        try {
            $safeAvatar = $this->resolveSafeAvatar($avatarPath);
            if ($safeAvatar !== null) {
                $dest = $sandboxDir.DIRECTORY_SEPARATOR.$safeAvatar['filename'];
                if (! @copy($safeAvatar['path'], $dest)) {
                    throw new RuntimeException('Unable to stage avatar image into Typst sandbox.');
                }
            }

            $command = [$executable, 'compile', '--root', $sandboxDir];
            foreach ($this->configuredFontPaths() as $fontPath) {
                $command[] = '--font-path';
                $command[] = $fontPath;
            }
            $command[] = '-';
            $command[] = '-';

            $process = new Process($command, $sandboxDir);
            $process->setTimeout($timeout);
            $process->setInput($typstSource);
            $process->run();

            if (! $process->isSuccessful()) {
                $error = trim($process->getErrorOutput() ?: $process->getOutput());
                throw new RuntimeException(
                    'Typst compilation failed (exit '.$process->getExitCode().'): '.($error !== '' ? $error : 'unknown error'),
                );
            }

            $pdf = $process->getOutput();
            if (! str_starts_with($pdf, '%PDF-')) {
                throw new RuntimeException('Typst output is not a valid PDF stream.');
            }

            return $pdf;
        } finally {
            $this->removeSandboxDirectory($sandboxDir);
        }
    }

    /**
     * Escape all special Typst markup syntax characters in arbitrary user text.
     *
     * Neutralizes: \, #, $, @, *, _, `, <, >, [, ], ~, =, //, --, and leading -, +, / on any line.
     * Preserves logical Arabic Unicode and combining marks (tashkeel/harakat) untouched.
     */
    public function escapeTypst(string $text): string
    {
        if ($text === '') {
            return '';
        }

        // Normalize line endings and strip control bytes / display-only BiDi embedding marks
        // so Typst's native #set text(dir: ...) and #text(dir: ltr)[...] own directionality cleanly.
        $clean = str_replace(["\r\n", "\r"], "\n", $text);
        $clean = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $clean);

        // Escape backslash FIRST so subsequent escapes are never double-escaped,
        // and trailing user backslashes can never escape an enclosing `]`.
        $escaped = strtr($clean, [
            '\\' => '\\\\',
            '#' => '\\#',
            '$' => '\\$',
            '@' => '\\@',
            '*' => '\\*',
            '_' => '\\_',
            '`' => '\\`',
            '<' => '\\<',
            '>' => '\\>',
            '[' => '\\[',
            ']' => '\\]',
            '~' => '\\~',
            '=' => '\\=',
        ]);

        // Neutralize line comments (`//`, `///`) and en/em-dash shorthands (`--`, `---`) anywhere on a line.
        $escaped = (string) preg_replace(
            ['/\/(?=\/)|(?<=\/)\//u', '/-(?=-)|(?<=-)-/u'],
            ['\\\\/', '\\\\-'],
            $escaped,
        );

        // Neutralize leading list/term markers (`-`, `+`, `/`) at start of string or any line.
        return (string) preg_replace('/^(\h*)([-+\/])/mu', '$1\\\\$2', $escaped);
    }

    /**
     * Format user text for Typst markup, wrapping LTR tokens (emails, phones, URLs)
     * inside `#text(dir: ltr)[...]` when rendering RTL Arabic documents.
     */
    public function formatText(?string $value, string $language): string
    {
        $raw = (string) $value;
        if ($raw === '') {
            return '';
        }

        if ($language !== 'ar') {
            return $this->escapeTypst($raw);
        }

        // Strip display-only BiDi marks once before tokenizing logical runs.
        $logical = (string) preg_replace('/[\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $raw);

        $pattern = '/('
            .'[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}'
            .'|(?:https?:\/\/|www\.|(?:linkedin|github)\.com\/)[^\s<>()\[\]،؛؟]+'
            .'|(?:\+|00)\d[\d\h\-().]{5,}\d'
            .'|\b05\d[\d\h\-]{6,}\d\b'
            .'|\((?:A[12]|B[12]|C[12])(?:\s*\/\s*[A-Za-z][A-Za-z\h\-]*)?\)'
            .'|(?<![A-Za-z0-9])(?:[A-Za-z][A-Za-z0-9]*(?:\+\+|#)[0-9.]*|\.[A-Za-z][A-Za-z0-9_.\-]*)'
            .')/u';

        $parts = preg_split($pattern, $logical, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (! is_array($parts)) {
            return $this->escapeTypst($logical);
        }

        $output = '';
        foreach ($parts as $index => $part) {
            if ($part === '') {
                continue;
            }

            if ($index % 2 === 1) {
                $core = (string) preg_replace('/[.,;:!?،؛؟]+$/u', '', $part);
                $trailing = substr($part, strlen($core));
                if ($core !== '') {
                    $output .= '#text(dir: ltr)['.$this->escapeTypst($core).']';
                }
                if ($trailing !== '') {
                    $escapedTrailing = $this->escapeTypst($trailing);
                    if (str_ends_with($output, ']') && str_starts_with($escapedTrailing, ';')) {
                        $escapedTrailing = '\\'.$escapedTrailing;
                    }
                    $output .= $escapedTrailing;
                }
            } else {
                $escapedPart = $this->escapeTypst($part);
                if (str_ends_with($output, ']') && str_starts_with($escapedPart, ';')) {
                    $escapedPart = '\\'.$escapedPart;
                }
                $output .= $escapedPart;
            }
        }

        return $output;
    }

    /**
     * Format a date range string without inverting Arabic month/status ranges in RTL documents,
     * while keeping purely Latin/numeric date ranges (e.g. `2020 – 2024`, `Jan 2020 – Present`) LTR.
     */
    private function formatDateRange(string $dateRange, string $lang): string
    {
        if ($lang !== 'ar') {
            return $this->formatText($dateRange, $lang);
        }

        return preg_match('/\p{Arabic}/u', $dateRange) === 1
            ? $this->formatText($dateRange, $lang)
            : $this->formatLtrToken($dateRange, $lang);
    }

    /**
     * Format a dedicated LTR token (email, phone, URL) so it never flips in RTL documents.
     */
    public function formatLtrToken(?string $value, string $language): string
    {
        $trimmed = trim((string) $value);
        if ($trimmed === '') {
            return '';
        }

        $escaped = $this->escapeTypst($trimmed);

        return $language === 'ar'
            ? '#text(dir: ltr)['.$escaped.']'
            : $escaped;
    }

    /**
     * Normalize an email address into an ATS-safe `mailto:` URI, or null if invalid.
     */
    public static function normalizeMailtoUri(?string $email): ?string
    {
        $clean = trim((string) preg_replace('/[\x00-\x1F\x7F\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', (string) $email));
        if ($clean === '' || preg_match('/[\s?#&\/]/u', $clean) === 1) {
            return null;
        }

        if (filter_var($clean, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return 'mailto:'.$clean;
    }

    /**
     * Normalize a phone number into an RFC 3966 `tel:` URI (converting KSA 05xxxxxxxx -> +9665xxxxxxxx).
     */
    public static function normalizeTelUri(?string $phone): ?string
    {
        $clean = trim((string) preg_replace('/[\x00-\x1F\x7F\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', (string) $phone));
        if ($clean === '') {
            return null;
        }

        // Convert Arabic-Indic and Extended Arabic-Indic numerals to ASCII digits.
        $ascii = strtr($clean, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);

        // Strip visual separators while rejecting alphabetic/unexpected characters.
        $compact = (string) preg_replace('/[\h\-.()\/]+/u', '', $ascii);
        if (preg_match('/^\+?\d+$/', $compact) !== 1) {
            return null;
        }

        if (preg_match('/^05\d{8}$/', $compact) === 1) {
            $normalized = '+966'.substr($compact, 1);
        } elseif (preg_match('/^00(\d{7,15})$/', $compact, $matches) === 1) {
            $normalized = '+'.$matches[1];
        } elseif (preg_match('/^9665\d{8}$/', $compact) === 1) {
            $normalized = '+'.$compact;
        } elseif (preg_match('/^\+?\d{7,15}$/', $compact) === 1) {
            $normalized = $compact;
        } else {
            return null;
        }

        return 'tel:'.$normalized;
    }

    /**
     * Normalize an HTTP(S) URL (auto-prefixing bare `linkedin.com/...`, `www....`, or `host.tld/path` with `https://`)
     * and strictly enforce the `http://` / `https://` scheme allowlist.
     */
    public static function normalizeHttpUrl(?string $url): ?string
    {
        $clean = trim((string) preg_replace('/[\x00-\x1F\x7F\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', (string) $url));
        if ($clean === '' || preg_match('/[\s<>"\'\\\\]/u', $clean) === 1) {
            return null;
        }

        if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', $clean, $schemeMatch) === 1) {
            $scheme = strtolower($schemeMatch[1]);
            if (! in_array($scheme, ['http', 'https'], true)) {
                return null;
            }
            if (preg_match('/^https?:\/\//i', $clean) !== 1) {
                return null;
            }
            $candidate = $scheme.substr($clean, strlen($schemeMatch[1]));
        } else {
            if (str_starts_with($clean, '//')) {
                return null;
            }
            $isBareUrl = preg_match('/^www\.[a-z0-9\-]+(?:\.[a-z0-9\-]+)+(?:\/[^\s]*)?$/i', $clean) === 1
                || preg_match('/^(?:linkedin|github)\.com(?:\/[^\s]*)?$/i', $clean) === 1
                || preg_match('/^[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?)+\.[a-z]{2,}\/[^\s]*$/i', $clean) === 1
                || preg_match('/^[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?\.[a-z]{2,}\/[^\s]*$/i', $clean) === 1;

            if (! $isBareUrl) {
                return null;
            }

            $candidate = 'https://'.$clean;
        }

        $parts = parse_url($candidate);
        if (! is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || ! str_contains($host, '.')) {
            return null;
        }

        if (filter_var($candidate, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        return $candidate;
    }

    /**
     * Render a clickable ATS-safe Typst `#link("href")[#text(dir: ltr)[display]]`.
     */
    private function formatTypstLink(string $href, string $displayText): string
    {
        return sprintf(
            '#link("%s")[#text(dir: ltr)[%s]]',
            $this->escapeTypstString($href),
            $this->escapeTypst($displayText),
        );
    }

    private function formatEmailLink(?string $email, string $language): string
    {
        $trimmed = trim((string) $email);
        if ($trimmed === '') {
            return '';
        }

        $uri = self::normalizeMailtoUri($trimmed);

        return $uri !== null
            ? $this->formatTypstLink($uri, $trimmed)
            : $this->formatLtrToken($trimmed, $language);
    }

    private function formatPhoneLink(?string $phone, string $language): string
    {
        $trimmed = trim((string) $phone);
        if ($trimmed === '') {
            return '';
        }

        $uri = self::normalizeTelUri($trimmed);

        return $uri !== null
            ? $this->formatTypstLink($uri, $trimmed)
            : $this->formatLtrToken($trimmed, $language);
    }

    private function formatUrlLink(?string $url, string $language): string
    {
        $trimmed = trim((string) $url);
        if ($trimmed === '') {
            return '';
        }

        $uri = self::normalizeHttpUrl($trimmed);

        return $uri !== null
            ? $this->formatTypstLink($uri, $trimmed)
            : $this->formatLtrToken($trimmed, $language);
    }

    /**
     * Escape a string for inclusion inside a Typst double-quoted string literal `"..."`.
     */
    private function escapeTypstString(string $value): string
    {
        $clean = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $value);
        $clean = str_replace(["\r\n", "\r", "\n", "\t"], ' ', $clean);

        return strtr($clean, [
            '\\' => '\\\\',
            '"' => '\\"',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveProfile(string $slug, ?CvTemplate $template): array
    {
        $profile = self::TEMPLATE_PROFILES[$slug] ?? self::TEMPLATE_PROFILES['ats-classic-professional'];

        if ($template === null) {
            return $profile;
        }

        $colors = $template->color_tokens ?: [];
        if (isset($colors['primary']) && $this->isValidHexColor((string) $colors['primary'])) {
            $profile['primary_color'] = (string) $colors['primary'];
            $profile['name_color'] = (string) $colors['primary'];
            $profile['rule_color'] = (string) $colors['primary'];
        }
        if (isset($colors['accent']) && $this->isValidHexColor((string) $colors['accent'])) {
            $profile['accent_color'] = (string) $colors['accent'];
        }

        $profile['name_color'] ??= $profile['primary_color'];

        $style = $template->config_json['style'] ?? [];
        if (is_array($style)) {
            foreach (['name_color', 'text_color', 'muted_color', 'rule_color', 'divider_color', 'accent_color'] as $colorKey) {
                if (isset($style[$colorKey]) && $this->isValidHexColor((string) $style[$colorKey])) {
                    $profile[$colorKey] = (string) $style[$colorKey];
                }
            }
            if (isset($style['heading_color']) && $this->isValidHexColor((string) $style['heading_color'])) {
                $profile['primary_color'] = (string) $style['heading_color'];
            }
            foreach (['font_size', 'name_size', 'section_title_size'] as $sizeKey) {
                if (isset($style[$sizeKey]) && is_numeric($style[$sizeKey])) {
                    $profile[$sizeKey] = max(6.0, min(40.0, (float) $style[$sizeKey]));
                }
            }
            if (array_key_exists('uppercase_name', $style)) {
                $profile['uppercase_name'] = filter_var($style['uppercase_name'], FILTER_VALIDATE_BOOLEAN);
            }
            if (array_key_exists('uppercase_section_titles', $style)) {
                $profile['uppercase_sections'] = filter_var($style['uppercase_section_titles'], FILTER_VALIDATE_BOOLEAN);
            }
            if (array_key_exists('show_contact_separator', $style) && ! filter_var($style['show_contact_separator'], FILTER_VALIDATE_BOOLEAN)) {
                $profile['contact_separator'] = '  |  ';
            }
        }

        return $profile;
    }

    /**
     * @param  array<string, mixed>  $profile
     */
    private function renderHeader(
        ResolvedCvDocument $document,
        array $profile,
        string $lang,
        bool $isRtl,
        string $startSide,
        string $endSide,
        ?string $avatarFilename = null,
    ): string {
        $rawName = trim($document->fullName);
        if (! $isRtl && ! empty($profile['uppercase_name'])) {
            $rawName = mb_strtoupper($rawName, 'UTF-8');
        }
        $nameMarkup = $this->formatText($rawName, $lang);
        $headlineMarkup = $this->formatText(trim($document->headline), $lang);

        $contacts = array_values(array_filter([
            $this->formatPhoneLink($document->phone, $lang),
            $this->formatEmailLink($document->email, $lang),
            $this->formatUrlLink($document->linkedin, $lang),
            $this->formatText(trim($document->location), $lang),
        ], fn (string $item): bool => $item !== ''));

        $separator = $this->escapeTypst((string) $profile['contact_separator']);
        $contactLine = implode($separator, $contacts);

        $nameSize = $this->formatNumber((float) $profile['name_size']);
        $subSize = $this->formatNumber(max(7.5, (float) $profile['font_size'] - 0.5));
        $primary = (string) $profile['primary_color'];
        $nameColor = (string) ($profile['name_color'] ?? $primary);
        $muted = (string) $profile['muted_color'];
        $rule = (string) $profile['rule_color'];

        $avatarBox = $avatarFilename !== null
            ? sprintf(
                '#box(width: 22mm, height: 22mm, radius: 11mm, clip: true)[#image("%s", width: 22mm, height: 22mm, fit: "cover")]',
                $this->escapeTypstString($avatarFilename),
            )
            : null;

        $blockLines = static function (array $items, string $spacing): string {
            $filtered = array_values(array_filter($items, fn (string $item): bool => trim($item) !== ''));
            if ($filtered === []) {
                return '';
            }
            if (count($filtered) === 1) {
                return $filtered[0];
            }

            $lastIdx = count($filtered) - 1;
            $blocks = [];
            foreach ($filtered as $idx => $item) {
                $below = $idx === $lastIdx ? '0pt' : $spacing;
                $blocks[] = sprintf('#block(width: 100%%, above: 0pt, below: %s)[%s]', $below, $item);
            }

            return implode("\n", $blocks);
        };

        $identityLines = [];
        if ($nameMarkup !== '') {
            $tracking = ! $isRtl && ! empty($profile['uppercase_name']) ? ', tracking: 0.8pt' : '';
            $identityLines[] = sprintf(
                '#text(size: %spt, weight: "bold", fill: rgb("%s")%s)[%s]',
                $nameSize,
                $nameColor,
                $tracking,
                $nameMarkup,
            );
        }
        if ($headlineMarkup !== '') {
            $identityLines[] = sprintf(
                '#text(size: %spt, weight: "bold", fill: rgb("%s"))[%s]',
                $subSize,
                $muted,
                $headlineMarkup,
            );
        }

        if ($identityLines === [] && $contactLine === '' && $avatarBox === null) {
            return '';
        }

        $layout = (string) $profile['header_layout'];

        if ($layout === 'split_two_column') {
            $leftIdentity = $blockLines($identityLines, '3pt');
            $leftCell = $avatarBox !== null
                ? sprintf(
                    '#grid(columns: (auto, 1fr), column-gutter: 8pt, align: (horizon, %s), [%s], [%s])',
                    $startSide,
                    $avatarBox,
                    $leftIdentity,
                )
                : $leftIdentity;
            $rightCell = $contacts !== []
                ? sprintf(
                    '#text(size: %spt, fill: rgb("%s"))[%s]',
                    $subSize,
                    $muted,
                    implode('#linebreak();', $contacts),
                )
                : '';

            return implode("\n", [
                sprintf(
                    '#block(width: 100%%, breakable: false, stroke: (bottom: 1.2pt + rgb("%s")), inset: (bottom: 5pt), below: 4pt)[',
                    $rule,
                ),
                sprintf(
                    '  #grid(columns: (1fr, auto), column-gutter: 12pt, align: (%s, %s), [%s], [%s])',
                    $startSide,
                    $endSide,
                    $leftCell,
                    $rightCell,
                ),
                ']',
            ]);
        }

        if ($layout === 'accent_sidebar_bar') {
            $stack = $identityLines;
            if ($contactLine !== '') {
                $stack[] = sprintf('#text(size: %spt, fill: rgb("%s"))[%s]', $subSize, $muted, $contactLine);
            }
            $stacked = $blockLines($stack, '3pt');
            $inner = $avatarBox !== null
                ? sprintf(
                    '#grid(columns: (auto, 1fr), column-gutter: 10pt, align: (horizon, %s), [%s], [%s])',
                    $startSide,
                    $avatarBox,
                    $stacked,
                )
                : $stacked;

            return implode("\n", [
                sprintf(
                    '#block(width: 100%%, breakable: false, stroke: (%s: 3pt + rgb("%s")), inset: (%s: 8pt, y: 2pt), below: 4pt)[',
                    $startSide,
                    $profile['accent_color'],
                    $startSide,
                ),
                '  '.$inner,
                ']',
            ]);
        }

        if ($layout === 'minimal_start') {
            $stack = $identityLines;
            if ($contactLine !== '') {
                $stack[] = sprintf('#text(size: %spt, fill: rgb("%s"))[%s]', $subSize, $muted, $contactLine);
            }
            $stacked = $blockLines($stack, '3.5pt');
            $inner = $avatarBox !== null
                ? sprintf(
                    '#grid(columns: (auto, 1fr), column-gutter: 10pt, align: (horizon, %s), [%s], [%s])',
                    $startSide,
                    $avatarBox,
                    $stacked,
                )
                : $stacked;

            return implode("\n", [
                '#block(width: 100%, breakable: false, below: 6pt)[',
                '  #align('.$startSide.')[',
                '    '.$inner,
                '  ]',
                ']',
            ]);
        }

        if ($layout === 'executive_framed') {
            $stack = $identityLines;
            if ($avatarBox !== null) {
                array_unshift($stack, $avatarBox);
            }
            if ($contactLine !== '') {
                $stack[] = sprintf('#text(size: %spt, fill: rgb("%s"))[%s]', $subSize, $muted, $contactLine);
            }

            return implode("\n", [
                sprintf(
                    '#block(width: 100%%, breakable: false, stroke: (top: 1pt + rgb("%s"), bottom: 2pt + rgb("%s")), inset: (y: 5pt), below: 4pt)[',
                    $rule,
                    $rule,
                ),
                '  #align(center)[',
                '    '.$blockLines($stack, '2.5pt'),
                '  ]',
                ']',
            ]);
        }

        // Centered classic & corporate formal
        $stack = $identityLines;
        if ($avatarBox !== null) {
            array_unshift($stack, $avatarBox);
        }
        if ($contactLine !== '') {
            $stack[] = sprintf('#text(size: %spt, fill: rgb("%s"))[%s]', $subSize, $muted, $contactLine);
        }

        return implode("\n", [
            sprintf(
                '#block(width: 100%%, breakable: false, stroke: (bottom: 1.5pt + rgb("%s")), inset: (bottom: 6pt), below: 4pt)[',
                $rule,
            ),
            '  #align(center)[',
            '    '.$blockLines($stack, '3.5pt'),
            '  ]',
            ']',
        ]);
    }

    /**
     * @param  array<string, mixed>  $section
     * @param  array<string, mixed>  $profile
     */
    private function renderSection(
        array $section,
        array $profile,
        string $lang,
        bool $isRtl,
        string $startSide,
        string $endSide,
    ): string {
        $type = (string) ($section['type'] ?? 'text');
        $key = (string) ($section['key'] ?? '');
        $rawTitle = trim((string) ($section['title'] ?? ''));
        if ($rawTitle === '') {
            return '';
        }

        $heading = $this->renderSectionHeading($rawTitle, $profile, $lang, $isRtl, $startSide);
        $sep = $isRtl ? '  |  ' : '  |  ';
        $escapedSep = $this->escapeTypst($sep);
        $fontSize = (float) $profile['font_size'];
        $subSize = $this->formatNumber(max(7.5, $fontSize - 0.5));
        $titleSize = $this->formatNumber((float) $profile['section_title_size']);
        $muted = (string) $profile['muted_color'];
        $accent = (string) $profile['accent_color'];
        $entryGap = (string) $profile['entry_gap'];

        if ($type === 'text') {
            $content = trim(LegacySectionParser::stripEditorial((string) ($section['content'] ?? '')));
            if ($content === '') {
                return '';
            }

            $bulletLines = $this->extractPureBullets($content);
            if ($bulletLines !== []) {
                $out = [
                    $heading,
                    '#block(width: 100%, above: 0pt, below: 0pt)[',
                ];
                foreach ($bulletLines as $bullet) {
                    $out[] = '  - '.$this->formatText($bullet, $lang);
                }
                $out[] = ']';

                return implode("\n", $out);
            }

            $paragraphs = array_values(array_filter(
                array_map('trim', preg_split('/\R+/u', $content) ?: []),
                fn (string $line): bool => $line !== '',
            ));
            $formattedBody = implode('#linebreak();', array_map(fn (string $p): string => $this->formatText($p, $lang), $paragraphs));
            $breakableAttr = mb_strlen($content, 'UTF-8') <= 600 ? ', breakable: false' : '';

            return implode("\n", [
                $heading,
                sprintf('#block(width: 100%%%s, above: 0pt, below: 0pt)[%s]', $breakableAttr, $formattedBody),
            ]);
        }

        if ($type === 'tags') {
            $groups = is_array($section['groups'] ?? null) ? $section['groups'] : [];
            if ($groups !== []) {
                $renderedGroups = [];
                foreach (array_values($groups) as $group) {
                    $items = array_values(array_filter(array_map('trim', (array) ($group['items'] ?? [])), fn (string $s): bool => $s !== ''));
                    if ($items === []) {
                        continue;
                    }
                    $cat = trim((string) ($group['category'] ?? ''));
                    $itemsMarkup = implode(', ', array_map(fn (string $item): string => $this->formatText($item, $lang), $items));
                    $renderedGroups[] = $cat !== ''
                        ? sprintf('#text(weight: "bold", fill: rgb("%s"))[%s%s]%s', $accent, $this->formatText($cat, $lang), $escapedSep, $itemsMarkup)
                        : $itemsMarkup;
                }
                if ($renderedGroups === []) {
                    return '';
                }

                $out = [$heading];
                $lastIdx = count($renderedGroups) - 1;
                foreach ($renderedGroups as $idx => $lineMarkup) {
                    $below = $idx === $lastIdx ? '0pt' : '3.5pt';
                    $out[] = sprintf('#block(width: 100%%, breakable: false, above: 0pt, below: %s)[%s]', $below, $lineMarkup);
                }

                return implode("\n", $out);
            }

            $items = array_values(array_filter(array_map('trim', (array) ($section['items'] ?? [])), fn (string $s): bool => $s !== ''));
            $rawTagText = $items !== []
                ? implode(', ', $items)
                : trim((string) ($section['text'] ?? ''));
            if ($rawTagText === '') {
                return '';
            }

            $tagMarkup = $items !== []
                ? implode(', ', array_map(fn (string $item): string => $this->formatText($item, $lang), $items))
                : $this->formatText($rawTagText, $lang);
            $breakableAttr = mb_strlen($rawTagText, 'UTF-8') <= 600 ? ', breakable: false' : '';

            return implode("\n", [
                $heading,
                sprintf('#block(width: 100%%%s, above: 0pt, below: 0pt)[%s]', $breakableAttr, $tagMarkup),
            ]);
        }

        $entries = is_array($section['entries'] ?? null) ? array_values($section['entries']) : [];
        if ($entries === []) {
            return '';
        }

        if ($key === 'languages') {
            $parts = [];
            foreach ($entries as $entry) {
                $name = trim((string) ($entry['title'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $level = trim((string) ($entry['subtitle'] ?? ''));
                $parts[] = $this->formatText($name, $lang)
                    .($level !== '' ? ': '.$this->formatText($level, $lang) : '');
            }
            if ($parts === []) {
                return '';
            }

            return implode("\n", [
                $heading,
                sprintf(
                    '#block(width: 100%%, breakable: false, above: 0pt, below: 0pt)[#text(size: %spt, fill: rgb("%s"))[%s]]',
                    $this->formatNumber(max(7.5, $fontSize - 0.8)),
                    $muted,
                    implode($escapedSep, $parts),
                ),
            ]);
        }

        if ($key === 'education') {
            $renderedRows = [];
            foreach ($entries as $entry) {
                $deg = trim((string) ($entry['title'] ?? ''));
                $details = array_values(array_filter([
                    trim((string) ($entry['subtitle'] ?? '')),
                    ...array_map('trim', preg_split('/\R+/u', (string) ($entry['description'] ?? '')) ?: []),
                ], fn (string $s): bool => $s !== ''));
                $dateRange = trim((string) ($entry['date_range'] ?? ''));

                $leftMarkup = $deg !== '' ? '#strong['.$this->formatText($deg, $lang).']' : '';
                foreach ($details as $detail) {
                    $leftMarkup .= sprintf(
                        '#text(fill: rgb("%s"))[%s%s]',
                        $muted,
                        $leftMarkup !== '' ? $escapedSep : '',
                        $this->formatText($detail, $lang),
                    );
                }

                if ($leftMarkup === '' && $dateRange === '') {
                    continue;
                }

                $renderedRows[] = $dateRange !== ''
                    ? sprintf(
                        '#grid(columns: (1fr, auto), column-gutter: 8pt, align: (%s, %s), [%s], [#text(size: %spt, weight: "bold", fill: rgb("%s"))[%s]])',
                        $startSide,
                        $endSide,
                        $leftMarkup,
                        $subSize,
                        $muted,
                        $this->formatDateRange($dateRange, $lang),
                    )
                    : $leftMarkup;
            }

            if ($renderedRows === []) {
                return '';
            }

            $out = [$heading];
            $lastIdx = count($renderedRows) - 1;
            foreach ($renderedRows as $idx => $rowMarkup) {
                $below = $idx === $lastIdx ? '0pt' : '4pt';
                $out[] = sprintf('#block(width: 100%%, breakable: false, above: 0pt, below: %s)[%s]', $below, $rowMarkup);
            }

            return implode("\n", $out);
        }

        if ($key === 'certifications') {
            $certItems = [];
            foreach ($entries as $entry) {
                $title = trim((string) ($entry['title'] ?? ''));
                $parts = array_values(array_filter([
                    trim((string) ($entry['subtitle'] ?? '')),
                    trim((string) ($entry['date_range'] ?? '')),
                    trim((string) ($entry['description'] ?? '')),
                ], fn (string $s): bool => $s !== ''));

                $itemMarkup = $title !== '' ? '#strong['.$this->formatText($title, $lang).']' : '';
                foreach ($parts as $part) {
                    $itemMarkup .= sprintf(
                        '#text(fill: rgb("%s"))[%s%s]',
                        $muted,
                        $itemMarkup !== '' ? $escapedSep : '',
                        $this->formatText($part, $lang),
                    );
                }
                if ($itemMarkup !== '') {
                    $certItems[] = $itemMarkup;
                }
            }

            if ($certItems === []) {
                return '';
            }

            $out = [
                $heading,
                '#block(width: 100%, above: 0pt, below: 0pt)[',
            ];
            foreach ($certItems as $itemMarkup) {
                $out[] = '  - '.$itemMarkup;
            }
            $out[] = ']';

            return implode("\n", $out);
        }

        // General structured entries (experience, projects, etc.)
        $out = [];
        $renderedEntryIndex = 0;
        foreach ($entries as $entry) {
            $role = trim((string) ($entry['title'] ?? ''));
            $subtitle = trim((string) ($entry['subtitle'] ?? ''));
            $location = trim((string) ($entry['location'] ?? ''));
            $dateRange = trim((string) ($entry['date_range'] ?? ''));
            $description = trim(LegacySectionParser::stripEditorial((string) ($entry['description'] ?? '')));
            $bullets = array_values(array_filter(
                array_map(fn (mixed $b): string => is_string($b) ? trim(LegacySectionParser::stripEditorial($b)) : '', (array) ($entry['bullets'] ?? [])),
                fn (string $b): bool => $b !== '',
            ));

            $roleCell = $role !== ''
                ? sprintf('#text(size: %spt, weight: "bold", fill: rgb("%s"))[%s]', $titleSize, $accent, $this->formatText($role, $lang))
                : '';

            $headerRow = $dateRange !== ''
                ? sprintf(
                    '#grid(columns: (1fr, auto), column-gutter: 8pt, align: (%s, %s), [%s], [#text(size: %spt, weight: "bold", fill: rgb("%s"))[%s]])',
                    $startSide,
                    $endSide,
                    $roleCell,
                    $subSize,
                    $muted,
                    $this->formatDateRange($dateRange, $lang),
                )
                : $roleCell;

            $companyLine = '';
            if ($subtitle !== '' || $location !== '') {
                $subFormatted = $key === 'projects' && self::normalizeHttpUrl($subtitle) !== null
                    ? $this->formatUrlLink($subtitle, $lang)
                    : $this->formatText($subtitle, $lang);
                $locFormatted = $this->formatText($location, $lang);
                $companyLine = $subFormatted.($subFormatted !== '' && $locFormatted !== '' ? $escapedSep : '').$locFormatted;
            }

            $hasBody = $description !== '' || $bullets !== [];
            if ($headerRow === '' && $companyLine === '' && ! $hasBody) {
                continue;
            }

            if ($renderedEntryIndex === 0) {
                $out[] = $heading;
            }

            // Keep only the entry header (title/dates + company/subtitle/location) non-breakable & sticky
            // so long multi-paragraph descriptions and bullets flow naturally across page breaks.
            if ($headerRow !== '' || $companyLine !== '') {
                $aboveVal = $renderedEntryIndex === 0 ? '0pt' : $entryGap;
                $belowVal = $hasBody ? '4.5pt' : '0pt';
                $stickyAttr = $hasBody ? ', sticky: true' : '';

                $headLines = [sprintf('#block(width: 100%%, breakable: false%s, above: %s, below: %s)[', $stickyAttr, $aboveVal, $belowVal)];
                if ($headerRow !== '' && $companyLine !== '') {
                    $headLines[] = '  #block(width: 100%, above: 0pt, below: 4pt)['.$headerRow.']';
                    $headLines[] = '  #block(width: 100%, above: 0pt, below: 0pt)[#strong['.$companyLine.']]';
                } elseif ($headerRow !== '') {
                    $headLines[] = '  '.$headerRow;
                } else {
                    $headLines[] = '  #strong['.$companyLine.']';
                }
                $headLines[] = ']';

                $out[] = implode("\n", $headLines);
            }

            if ($description !== '') {
                $descParts = array_values(array_filter(array_map('trim', preg_split('/\R+/u', $description) ?: []), fn (string $s): bool => $s !== ''));
                $descMarkup = implode('#linebreak();', array_map(fn (string $p): string => $this->formatText($p, $lang), $descParts));
                $italicAttr = ! $isRtl ? ', style: "italic"' : '';
                $descBelow = $bullets !== [] ? '3pt' : '0pt';
                $descAbove = ($headerRow === '' && $companyLine === '' && $renderedEntryIndex > 0) ? $entryGap : '0pt';
                $out[] = sprintf('#block(width: 100%%, above: %s, below: %s)[#text(size: %spt, fill: rgb("%s")%s)[%s]]', $descAbove, $descBelow, $subSize, $muted, $italicAttr, $descMarkup);
            }

            if ($bullets !== []) {
                $bulletsAbove = ($headerRow === '' && $companyLine === '' && $description === '' && $renderedEntryIndex > 0) ? $entryGap : '0pt';
                $bulletBlock = [sprintf('#block(width: 100%%, above: %s, below: 0pt)[', $bulletsAbove)];
                foreach ($bullets as $bullet) {
                    $bulletBlock[] = '  - '.$this->formatText($bullet, $lang);
                }
                $bulletBlock[] = ']';
                $out[] = implode("\n", $bulletBlock);
            }

            $renderedEntryIndex++;
        }

        return implode("\n", $out);
    }

    /**
     * @param  array<string, mixed>  $profile
     */
    private function renderSectionHeading(
        string $rawTitle,
        array $profile,
        string $lang,
        bool $isRtl,
        string $startSide,
    ): string {
        $displayTitle = (! $isRtl && ! empty($profile['uppercase_sections']))
            ? mb_strtoupper($rawTitle, 'UTF-8')
            : $rawTitle;

        $titleMarkup = $this->formatText($displayTitle, $lang);
        $titleSize = $this->formatNumber((float) $profile['section_title_size']);
        $primary = (string) $profile['primary_color'];
        $divider = (string) $profile['divider_color'];
        $sectionGap = (string) $profile['section_gap'];
        $tracking = (! $isRtl && ! empty($profile['uppercase_sections'])) ? ', tracking: 0.7pt' : '';
        $style = (string) $profile['section_style'];

        if ($style === 'accent_side_stroke') {
            return sprintf(
                '#block(width: 100%%, sticky: true, above: %s, below: 5pt, stroke: (%s: 2.5pt + rgb("%s")), inset: (%s: 6pt, y: 1.5pt))[#text(size: %spt, weight: "bold", fill: rgb("%s")%s)[%s]]',
                $sectionGap,
                $startSide,
                $profile['accent_color'],
                $startSide,
                $titleSize,
                $primary,
                $tracking,
                $titleMarkup,
            );
        }

        if ($style === 'corporate_boxed') {
            return sprintf(
                '#block(width: 100%%, sticky: true, above: %s, below: 5pt, fill: rgb("#f3f4f6"), stroke: (bottom: 0.8pt + rgb("%s")), inset: (x: 5pt, y: 2.5pt))[#text(size: %spt, weight: "bold", fill: rgb("%s")%s)[%s]]',
                $sectionGap,
                $divider,
                $titleSize,
                $primary,
                $tracking,
                $titleMarkup,
            );
        }

        $ruleThickness = match ($style) {
            'minimal_hairline' => '0.5pt',
            'executive_band', 'technical_rule' => '1pt',
            default => '0.75pt',
        };

        return sprintf(
            '#block(width: 100%%, sticky: true, above: %s, below: 5pt, stroke: (bottom: %s + rgb("%s")), inset: (bottom: 2.5pt))[#text(size: %spt, weight: "bold", fill: rgb("%s")%s)[%s]]',
            $sectionGap,
            $ruleThickness,
            $divider,
            $titleSize,
            $primary,
            $tracking,
            $titleMarkup,
        );
    }

    /**
     * Resolve structured sections from ResolvedCvDocument, falling back to scalar fields if structuredSections is empty.
     *
     * @return list<array<string, mixed>>
     */
    private function resolveSections(ResolvedCvDocument $document, string $lang): array
    {
        $structured = $document->toStructuredSections();
        if ($structured !== []) {
            return $structured;
        }

        $isAr = $lang === 'ar';
        $fallback = [];
        $scalarMap = [
            ['key' => 'summary', 'type' => 'text', 'title' => $isAr ? 'الملخص المهني' : 'Professional Summary', 'value' => $document->summary],
            ['key' => 'skills', 'type' => 'tags', 'title' => $isAr ? 'المهارات' : 'Core Competencies', 'value' => $document->skills],
            ['key' => 'experience', 'type' => 'text', 'title' => $isAr ? 'الخبرة المهنية' : 'Professional Experience', 'value' => $document->experience],
            ['key' => 'education', 'type' => 'text', 'title' => $isAr ? 'التعليم' : 'Education', 'value' => $document->education],
            ['key' => 'certifications', 'type' => 'text', 'title' => $isAr ? 'الشهادات' : 'Certifications', 'value' => $document->certifications],
            ['key' => 'projects', 'type' => 'text', 'title' => $isAr ? 'المشاريع' : 'Projects', 'value' => $document->projects],
            ['key' => 'languages', 'type' => 'text', 'title' => $isAr ? 'اللغات' : 'Languages', 'value' => $document->languages],
        ];

        foreach ($scalarMap as $item) {
            if (trim($item['value']) === '') {
                continue;
            }
            if ($item['type'] === 'tags') {
                $fallback[] = [
                    'id' => $item['key'],
                    'key' => $item['key'],
                    'type' => 'tags',
                    'title' => $item['title'],
                    'items' => [],
                    'groups' => [],
                    'text' => $item['value'],
                ];
            } else {
                $fallback[] = [
                    'id' => $item['key'],
                    'key' => $item['key'],
                    'type' => 'text',
                    'title' => $item['title'],
                    'content' => $item['value'],
                ];
            }
        }

        return $fallback;
    }

    private function watermarkExpression(string $lang): string
    {
        $label = $lang === 'ar'
            ? 'معاينة سيرتي · للاطلاع فقط'
            : 'SIRATI PREVIEW · FOR EVALUATION ONLY';

        return sprintf(
            'rotate(-30deg, box(inset: (x: 18pt, y: 10pt), radius: 6pt, stroke: (paint: rgb(220, 38, 38, 42%%), thickness: 1.5pt, dash: "dashed"))[#text(size: 20pt, weight: "bold", fill: rgb(220, 38, 38, 42%%))[%s]])',
            $this->escapeTypst($label),
        );
    }

    /**
     * @return list<string>
     */
    private function extractPureBullets(string $text): array
    {
        $lines = array_values(array_filter(
            array_map('trim', preg_split('/\R/u', $text) ?: []),
            fn (string $line): bool => $line !== '',
        ));

        if ($lines === []) {
            return [];
        }

        $bullets = [];
        foreach ($lines as $line) {
            if (preg_match('/^[-*•]\s+(.+)$/u', $line, $matches) !== 1) {
                return [];
            }
            $bullets[] = trim($matches[1]);
        }

        return $bullets;
    }

    /**
     * @return list<string>
     */
    private function configuredFontPaths(): array
    {
        $paths = config('services.typst.font_paths', []);
        if (! is_array($paths)) {
            return [];
        }

        $existing = [];
        foreach ($paths as $path) {
            if (! is_string($path)) {
                continue;
            }
            $trimmed = trim($path);
            if ($trimmed === '' || ! @is_dir($trimmed)) {
                continue;
            }
            $resolved = @realpath($trimmed);
            if ($resolved !== false && @is_dir($resolved)) {
                $existing[] = $resolved;
            }
        }

        return $existing;
    }

    /**
     * Validate a candidate avatar path by magic bytes and return a fixed sandbox filename.
     *
     * @return array{path: string, filename: string}|null
     */
    private function resolveSafeAvatar(?string $avatarPath): ?array
    {
        if ($avatarPath === null) {
            return null;
        }

        $trimmed = trim($avatarPath);
        if ($trimmed === '' || ! @is_file($trimmed) || ! @is_readable($trimmed)) {
            return null;
        }

        $header = @file_get_contents($trimmed, false, null, 0, 12);
        if (! is_string($header) || strlen($header) < 3) {
            return null;
        }

        if (str_starts_with($header, "\xFF\xD8\xFF")) {
            return ['path' => $trimmed, 'filename' => 'avatar.jpg'];
        }

        if (str_starts_with($header, "\x89PNG\r\n\x1a\n")) {
            return ['path' => $trimmed, 'filename' => 'avatar.png'];
        }

        // WebP is only supported in Typst >= 0.14.0; skip safely on older binaries
        // rather than failing PDF compilation.
        return null;
    }

    private function createEmptySandboxDirectory(): string
    {
        $base = rtrim(sys_get_temp_dir(), '/\\');
        $sandboxDir = $base.DIRECTORY_SEPARATOR.'sirati-typst-'.Str::uuid()->toString();

        if (! @mkdir($sandboxDir, 0700, true) && ! @is_dir($sandboxDir)) {
            throw new RuntimeException('Unable to create empty Typst sandbox root directory.');
        }

        return $sandboxDir;
    }

    private function removeSandboxDirectory(string $sandboxDir): void
    {
        if (! @is_dir($sandboxDir)) {
            return;
        }

        $entries = @scandir($sandboxDir);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $target = $sandboxDir.DIRECTORY_SEPARATOR.$entry;
                if (@is_dir($target) && ! @is_link($target)) {
                    $this->removeSandboxDirectory($target);
                } else {
                    @unlink($target);
                }
            }
        }

        @rmdir($sandboxDir);
    }

    private function isValidHexColor(string $value): bool
    {
        return (bool) preg_match('/^#[0-9a-fA-F]{6}$/', $value);
    }

    private function formatNumber(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    private function sanitizeSlugComment(string $slug): string
    {
        return (string) preg_replace('/[^A-Za-z0-9._\-]/', '', $slug);
    }
}
