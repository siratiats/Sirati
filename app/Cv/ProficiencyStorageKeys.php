<?php

namespace App\Cv;

/**
 * On-disk Arabic identifiers for skill/language proficiency, mirrored from
 * Flutter `SkillStorageKeys` / `LanguageLevelStorageKeys`.
 *
 * Used to fill empty `en` on hydrate so English export of documents written
 * before bilingual writes does not fall back to Arabic. Unrecognised `ar`
 * values are left alone.
 */
final class ProficiencyStorageKeys
{
    /** @var array<string, string> */
    public const SKILL = [
        'مبتدئ' => 'Beginner',
        'متوسط' => 'Intermediate',
        'متقدم' => 'Advanced',
        'خبير' => 'Expert',
        'مهارات تقنية' => 'Technical skills',
        'مهارات قيادية وشخصية' => 'Interpersonal skills',
        'أدوات وبرمجيات' => 'Tools and software',
        'إدارة وتخطيط' => 'Management and planning',
        'مهارات عامة' => 'General skills',
    ];

    /** @var array<string, string> */
    public const LANGUAGE_LEVEL = [
        'اللغة الأم (Native)' => 'Native',
        'اللغة الأم' => 'Native',
        'طليق (C2 / Fluent)' => 'Fluent',
        'طليق' => 'Fluent',
        'مهني متقدم (C1)' => 'Advanced professional (C1)',
        'مهني متقدم' => 'Professional',
        'متقدم' => 'Advanced',
        'متوسط (B2)' => 'Intermediate (B2)',
        'متوسط' => 'Intermediate',
        'أساسي (A2)' => 'Elementary (A2)',
        'أساسي' => 'Elementary',
    ];

    /**
     * @param  array<string, string>  $map
     */
    public static function fillEmptyEnglish(LocalizedText $text, array $map): LocalizedText
    {
        if ($text->en !== '' || $text->ar === '') {
            return $text;
        }

        $trimmed = trim($text->ar);
        $en = $map[$trimmed] ?? '';
        if ($en === '') {
            $normalizedInput = self::normalizeArabic($trimmed);
            $withoutParens = self::normalizeArabic((string) preg_replace('/\s*\([^)]*\)\s*$/u', '', $trimmed));
            foreach ($map as $key => $value) {
                $normalizedKey = self::normalizeArabic($key);
                if ($normalizedKey === $normalizedInput || ($withoutParens !== '' && $normalizedKey === $withoutParens)) {
                    $en = $value;
                    break;
                }
            }
        }

        return $en === '' ? $text : $text->withEn($en);
    }

    private static function normalizeArabic(string $value): string
    {
        $clean = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', trim($value));
        $clean = str_replace(['أ', 'إ', 'آ', 'ٱ', 'ة', 'ى'], ['ا', 'ا', 'ا', 'ا', 'ه', 'ي'], $clean);
        $clean = (string) preg_replace('/\s+/u', ' ', $clean);

        return mb_strtolower(trim($clean), 'UTF-8');
    }
}
