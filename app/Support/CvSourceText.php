<?php

namespace App\Support;

use App\Cv\SpokenLanguages;
use App\Services\AtsScoringService;

/**
 * Reads the parts of an uploaded or pasted CV that every feature must agree on: which line opens
 * the work history, which line is the candidate's name, and which languages they listed.
 */
final class CvSourceText
{
    private const LONG_TITLE = '(?:(?:my|professional)\s+)?(?:curriculum\s+vit(?:ae|æ)|r[ée]sum[ée]|(?:ال)?سير[ةه]\s+(?:ال)?ذاتي[ةه](?:\s+(?:ال)?مهني[ةه])?)';

    private const SHORT_TITLE = '(?:my\s+)?c\.?\s?v\.?';

    /** Headings that mean "Languages" and nothing else: "Skills & Languages" stays a skills heading. */
    private const LANGUAGES_HEADING = '/^(#{1,6}\s*)?(?:languages?\s+(?:skills?|proficienc(?:y|ies)|abilit(?:y|ies)|knowledge|competenc(?:e|y|ies)|spoken|known)|(?:spoken|foreign|known)\s+languages?'
        .'|(?:ال)?(?:مهارات|قدرات|كفاءات|كفايات)\s+(?:ال)?لغوي[ةه]|(?:ال)?مهارات\s+اللغ(?:[ةه]|ات)|(?:إ|ا)(?:جادة|تقان)\s+اللغات|اللغات\s+(?:ال)?(?:أجنبي[ةه]|اجنبي[ةه]))\s*[:：]?$/iu';

    /**
     * A work-history heading in any wording the scorer knows ("الخبرة العملية", "Relevant
     * Experience") or a languages heading ("Language Skills", "المهارات اللغوية") as the plain
     * heading every extractor matches; any other line unchanged.
     */
    public static function canonicalHeading(string $line): string
    {
        if (preg_match(self::LANGUAGES_HEADING, trim($line), $m) === 1) {
            return ($m[1] ?? '').'Languages';
        }

        if (preg_match('/volunt|تطوع/iu', $line) === 1 || AtsScoringService::headingSection($line) !== 'experience') {
            return $line;
        }

        return (preg_match('/^#{1,6}\s*/u', trim($line), $marks) === 1 ? $marks[0] : '').'Experience';
    }

    /** $line without a leading document title: "Curriculum Vitae" -> '', "CV - Sara Ali" -> "Sara Ali". */
    public static function withoutDocumentTitle(string $line): string
    {
        $separator = '\s*[-–—:|]\s*';

        return trim((string) preg_replace(
            '/^\s*(?:'.self::LONG_TITLE.'(?!\p{L})(?:'.$separator.'|\s+(?:of|for)\s+|\s*)|'.self::SHORT_TITLE.'(?:'.$separator.'|\s+(?:of|for)\s+|\s*$))/iu',
            '',
            $line,
        ));
    }

    /**
     * The name in the header, or null when the text starts with its body. Document titles, contact
     * lines and "Personal Information" labels are skipped; a section heading or a paragraph ends
     * the header, so body text is never taken for a name.
     */
    public static function candidateName(string $text): ?string
    {
        $checked = 0;
        foreach (preg_split('/\R/u', $text) ?: [] as $raw) {
            $line = trim((string) $raw);
            if ($line === '') {
                continue;
            }
            if (++$checked > 6 || preg_match('/^#{2,}\s/u', $line) === 1) {
                return null;
            }

            $line = trim((string) preg_replace(['/^#\s+/u', '/^\*\*(.+)\*\*$/u'], ['', '$1'], $line));
            $line = self::withoutDocumentTitle($line);
            $line = trim((string) preg_replace('/^(?:(?:full\s+)?name|الاسم(?:\s+الكامل)?)\s*[:：]\s*/iu', '', $line));
            if ($line === ''
                || preg_match('/^(?:personal|contact)(?:\s+(?:information|info|details|data))?\s*:?$|^(?:ال)?(?:بيانات|معلومات)\s+(?:ال)?(?:شخصي[ةه]|تواصل|اتصال)\s*:?$/iu', $line) === 1
                || self::isContactLine($line)) {
                continue;
            }

            return mb_strlen($line) <= 160 && AtsScoringService::headingSection($line) === null ? $line : null;
        }

        return null;
    }

    /**
     * The spoken languages under a Languages heading ("Languages", "Language Skills", "المهارات
     * اللغوية") or after a "Languages:" label, one per line, or null when there are none. Language
     * names anywhere else in the CV ("managed French clients") are not something the user speaks.
     */
    public static function spokenLanguages(string $text, string $language): ?string
    {
        // Icon-font glyphs, emoji and bold marks stand around entries and headings in many designs.
        $text = (string) preg_replace('/[\p{So}\p{Co}\x{FE0E}\x{FE0F}\x{200D}]+|\*\*/u', '', $text);
        $found = [];
        $inside = false;
        $labelled = false;
        foreach (preg_split('/\R/u', $text) ?: [] as $raw) {
            $line = trim((string) $raw);
            if ($line === '') {
                continue;
            }

            $section = AtsScoringService::headingSection(self::canonicalHeading($line));
            if ($section !== null || preg_match('/^#{1,6}\s|^\W*(?:nationality|(?:ال)?جنسية)(?!\p{L})/iu', $line) === 1) {
                $inside = $section !== null && $section !== 'experience' && preg_match('/languages?|لغ(?:[ةه]|ات|وي)/iu', $line) === 1;
                $labelled = false;
            } elseif (preg_match('/^\W*(?:(?:spoken|foreign)\s+)?(?:languages?(?:\s+skills)?|(?:ال)?لغات)\W*?\s*[:：–—-]\s*(\S.*)$/iu', $line, $m) === 1) {
                $found[] = $m[1];
                $labelled = true;
            } elseif ($inside || $labelled) {
                $found[] = $line;
            }

            // A label owns its own line, and the next one only when the list visibly goes on.
            $labelled = $labelled && preg_match('/[,،;؛|\/]$/u', $line) === 1;
        }

        return $found === [] ? null : SpokenLanguages::salvage(implode("\n", $found), $language);
    }

    private static function isContactLine(string $line): bool
    {
        return str_contains($line, '@')
            || preg_match('/https?:\/\/|www\.|linkedin\.com/iu', $line) === 1
            || strlen((string) preg_replace('/\D/', '', ArabicIndicDigits::normalize($line))) >= 7;
    }
}
