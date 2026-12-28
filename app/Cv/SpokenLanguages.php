<?php

namespace App\Cv;

/**
 * Tells real languages from noise in a CV's Languages section, in Arabic and English.
 *
 * An entry is a language only when nothing is left after taking away language names, varieties,
 * levels and filler: "fluent in English" is one, "managed French clients" is not.
 */
final class SpokenLanguages
{
    /** English variety => Arabic one; both are matched after normalize(). */
    private const VARIETIES = [
        'standard' => 'الفصحى', 'classical' => 'الكلاسيكية', 'egyptian' => 'المصرية', 'sudanese' => 'السودانية', 'gulf' => 'الخليجية',
        'saudi' => 'السعودية', 'levantine' => 'الشامية', 'moroccan' => 'المغربية', 'algerian' => 'الجزائرية', 'tunisian' => 'التونسية',
        'iraqi' => 'العراقية', 'syrian' => 'السورية', 'lebanese' => 'اللبنانية', 'yemeni' => 'اليمنية', 'brazilian' => 'البرازيلية',
        'european' => 'الأوروبية', 'american' => 'الأمريكية', 'british' => 'البريطانية', 'canadian' => 'الكندية', 'swiss' => 'السويسرية',
        'simplified' => 'المبسطة', 'traditional' => 'التقليدية', 'business' => 'التجارية', 'medical' => 'الطبية',
    ];

    private const LEVELS = [
        'native', 'mother', 'tongue', 'fluent', 'fluently', 'fluency', 'basic', 'basics', 'beginner', 'elementary', 'intermediate', 'upper',
        'pre', 'advanced', 'professional', 'proficient', 'proficiency', 'conversational', 'excellent', 'good', 'fair', 'limited', 'full',
        'working', 'bilingual', 'very', 'a1', 'a2', 'b1', 'b2', 'c1', 'c2', 'n1', 'n2', 'n3', 'n4', 'n5',
        'الأم', 'أم', 'أصلي', 'طليق', 'طلاقة', 'بطلاقة', 'جيد', 'جدا', 'ممتاز', 'متقدم', 'متوسط', 'مبتدئ', 'أساسي', 'مهني', 'تامة', 'إجادة', 'إتقان',
    ];

    private const FILLER = [
        'language', 'languages', 'speaker', 'speaking', 'speak', 'spoken', 'written', 'read', 'reading', 'write', 'writing', 'listening',
        'level', 'first', 'second', 'third', 'modern', 'i', 'in', 'and', 'both', 'of', 'the', 'with', 'my', 'is', 'knowledge', 'command',
        'ielts', 'toefl', 'لغة', 'اللغات', 'لغتي', 'مستوى', 'في', 'و', 'أتحدث', 'تحدث', 'محادثة', 'كتابة', 'قراءة', 'استماع', 'ناطق', 'متحدث', 'أولى', 'ثانية',
    ];

    /** @var array{names: array<string, array{0: string, 1: string}>, index: array<string, string>, varieties: array<string, string>, levels: array<string, true>, filler: array<string, true>}|null */
    private static ?array $words = null;

    /**
     * $markdown with every language of $typed that the AI left out put back into its Languages
     * section, written in the CV's own language. Unchanged when nothing is missing.
     */
    public static function restoreInMarkdown(string $markdown, string $typed, string $language): string
    {
        if (trim($markdown) === '' || trim($typed) === '') {
            return $markdown;
        }

        $body = LegacySectionParser::markdownSections($markdown)['languages'] ?? '';
        $missing = self::missing(
            LegacySectionParser::languages($body, $language),
            self::entries(LegacySectionParser::languages($typed, $language)),
        );
        if ($missing === []) {
            return $markdown;
        }

        $lines = array_map(static fn (array $entry): string => self::line($entry, $language), $missing);
        $source = preg_split('/\R/u', $markdown) ?: [];
        $last = null;
        $items = 0;
        $inside = false;
        foreach ($source as $i => $line) {
            if (preg_match('/^##\s+(.+)$/u', $line, $m) === 1) {
                if ($last !== null) {
                    break;
                }
                $inside = array_key_exists('languages', LegacySectionParser::markdownSections("## {$m[1]}\n-"));
                $last = $inside ? $i : null;
            } elseif ($inside && preg_match('/[\p{L}\p{N}]/u', $line) === 1 && ! LegacySectionParser::isEditorialLine($line)) {
                $last = $i;
                $items++;
            }
        }

        if ($last === null) {
            return rtrim($markdown)."\n\n## ".($language === 'en' ? 'Languages' : 'اللغات')."\n".implode(' | ', $lines);
        }

        // Follow the style the reply already uses.
        $bullet = preg_match('/^\s*([-*•])\s+/u', $source[$last], $m) === 1 ? $m[1].' ' : null;
        if ($items === 0) {
            array_splice($source, $last + 1, 0, [implode(' | ', $lines)]);
        } elseif ($bullet !== null || $items > 1) {
            array_splice($source, $last + 1, 0, array_map(static fn (string $line): string => $bullet.$line, $lines));
        } else {
            $commas = ! str_contains($source[$last], '|') && preg_match('/[,،]/u', $source[$last], $m) === 1;
            $separator = $commas ? $m[0].' ' : ' | ';
            $source[$last] = rtrim($source[$last]).$separator.implode($separator, $lines);
        }

        return implode("\n", $source);
    }

    /** The real languages of an uploaded section, one per line, or null when it holds none. */
    public static function salvage(string $section, string $language): ?string
    {
        $lines = [];
        foreach (self::entries(LegacySectionParser::languages($section, $language)) as $entry) {
            if ($entry['code'] === null) {
                continue;
            }
            $key = $entry['code'].'/'.implode(' ', $entry['varieties']);
            if (! isset($lines[$key]) || (! str_contains($lines[$key], ':') && $entry['level'] !== '')) {
                $lines[$key] = $entry['name'].($entry['level'] === '' ? '' : ': '.$entry['level']);
            }
        }

        return $lines === [] ? null : implode("\n", $lines);
    }

    /**
     * True when a section holds real languages mixed with something that is not one.
     *
     * @param  list<LanguageSkill>  $skills
     */
    public static function isMixed(array $skills): bool
    {
        $languages = 0;
        $noise = 0;
        foreach ($skills as $skill) {
            $name = self::nameOf($skill);
            $found = self::analyse($name);
            if ($found['codes'] !== []) {
                $languages++;
            } elseif ($found['levelOnly'] || (self::wordCount($name) > 2 && ! self::isLevel(self::levelOf($skill)))) {
                $noise++;
            }
        }

        return $languages > 0 && $noise > 0;
    }

    /**
     * $previous reordered so that each item sits at the position of the same language in $current;
     * null where there is none. Unknown names keep their position when both lists are equally long.
     *
     * @param  list<LanguageSkill>|null  $current
     * @param  list<LanguageSkill>|null  $previous
     * @return list<LanguageSkill|null>|null
     */
    public static function align(?array $current, ?array $previous): ?array
    {
        if ($current === null || $previous === null || $current === [] || $previous === []) {
            return $previous;
        }

        $current = array_values($current);
        $previous = array_values($previous);
        $keys = static function (LanguageSkill $skill): array {
            $found = self::analyse(self::nameOf($skill));

            return [implode('+', $found['codes']), implode(' ', $found['varieties'])];
        };
        $before = array_map($keys, $previous);
        $now = array_map($keys, $current);
        $aligned = array_fill(0, count($current), null);
        $used = [];

        foreach ([true, false] as $exact) {
            foreach ($now as $i => $key) {
                foreach ($before as $j => $candidate) {
                    if ($aligned[$i] === null && ! isset($used[$j]) && $key[0] !== '' && $key[0] === $candidate[0] && (! $exact || $key[1] === $candidate[1])) {
                        $aligned[$i] = $previous[$j];
                        $used[$j] = true;
                    }
                }
            }
        }
        if (count($current) === count($previous)) {
            foreach ($now as $i => $key) {
                if ($aligned[$i] === null && ! isset($used[$i]) && ($key[0] === '' || $before[$i][0] === '')) {
                    $aligned[$i] = $previous[$i];
                }
            }
        }

        return $aligned;
    }

    /**
     * @param  list<LanguageSkill>  $ai
     * @param  list<array{code: ?string, varieties: list<string>, name: string, level: string}>  $typed
     * @return list<array{code: ?string, varieties: list<string>, name: string, level: string}>
     */
    private static function missing(array $ai, array $typed): array
    {
        $there = [];
        $unknown = 0;
        foreach ($ai as $skill) {
            $found = self::analyse(self::nameOf($skill));
            $detail = self::analyse(self::levelOf($skill))['varieties'];
            foreach ($found['codes'] as $code) {
                $there[] = ['code' => $code, 'varieties' => $found['varieties'], 'detail' => $detail, 'used' => false];
            }
            $unknown += $found['codes'] === [] && ! $found['levelOnly'] ? 1 : 0;
        }

        // Same variety first, so "Egyptian Arabic" never takes the place of "Arabic".
        foreach ([true, false] as $exact) {
            foreach ($typed as $i => $entry) {
                foreach ($there as $j => $candidate) {
                    if ($candidate['code'] === $entry['code'] && ! $candidate['used'] && (! $exact || $candidate['varieties'] === $entry['varieties'])) {
                        $there[$j]['used'] = true;
                        unset($typed[$i]);
                        break;
                    }
                }
            }
        }

        $missing = [];
        foreach ($typed as $entry) {
            if ($entry['code'] === null) {
                // An unknown name in the reply is most likely the translation of this one.
                if ($unknown-- > 0) {
                    continue;
                }
                $missing[] = $entry;

                continue;
            }
            $covered = false;
            foreach ([...$there, ...$missing] as $candidate) {
                $covered = $covered || ($candidate['code'] === $entry['code']
                    && array_diff($entry['varieties'], $candidate['varieties'], $candidate['detail'] ?? []) === []);
            }
            if (! $covered) {
                $missing[] = $entry;
            }
        }

        return $missing;
    }

    /**
     * What the user really listed: known languages (one item each, also for "Arabic and English"),
     * and unknown names that come with a level or stand in a list made mostly of known ones.
     *
     * @param  list<LanguageSkill>  $skills
     * @return list<array{code: ?string, varieties: list<string>, name: string, level: string}>
     */
    private static function entries(array $skills): array
    {
        $entries = [];
        $unknown = [];
        $previous = null;
        $noise = false;

        foreach ($skills as $skill) {
            $name = self::nameOf($skill);
            $level = self::levelOf($skill);
            $found = self::analyse($name);

            if ($found['codes'] === []) {
                if ($found['levelOnly']) {
                    // "Arabic", then "Native" on the next line.
                    if ($previous !== null && $level === '' && $entries[$previous]['level'] === '') {
                        $entries[$previous]['level'] = $name;
                    }
                } elseif (self::isLevel($level) && self::wordCount($name) <= 3) {
                    $entries[] = ['code' => null, 'varieties' => [], 'name' => $name, 'level' => $level];
                } elseif ($level === '' && self::wordCount($name) <= 2) {
                    $entries[] = ['code' => null, 'varieties' => [], 'name' => $name, 'level' => ''];
                    $unknown[] = array_key_last($entries);
                } else {
                    $noise = true;
                }
                $previous = null;

                continue;
            }

            $arabic = self::isArabic($name);
            foreach ($found['codes'] as $code) {
                $plain = count($found['codes']) === 1 && $found['level'] === '' && ! $found['filler'];
                $entries[] = [
                    'code' => $code,
                    'varieties' => $found['varieties'],
                    'name' => $plain ? $name : self::displayName($code, count($found['codes']) === 1 ? $found['varieties'] : [], $arabic ? 'ar' : 'en'),
                    // "Arabic native and English basic": which level belongs to which is a guess, so none is stated.
                    'level' => $level !== '' || count($found['codes']) > 1 ? $level : $found['level'],
                ];
            }
            $previous = count($found['codes']) === 1 ? array_key_last($entries) : null;
        }

        $known = count(array_filter($entries, static fn (array $entry): bool => $entry['code'] !== null));
        if ($noise || $known <= count($unknown)) {
            $entries = array_diff_key($entries, array_flip($unknown));
        }

        return array_values($entries);
    }

    /** @param  array{code: ?string, varieties: list<string>, name: string, level: string}  $entry */
    private static function line(array $entry, string $language): string
    {
        $foreign = static fn (string $text): bool => $text !== '' && self::isArabic($text) !== ($language !== 'en');
        $name = $entry['code'] !== null && $foreign($entry['name'])
            ? self::displayName($entry['code'], $entry['varieties'], $language)
            : $entry['name'];
        $level = $entry['level'];
        if ($foreign($level)) {
            if ($language === 'en') {
                $level = ProficiencyStorageKeys::fillEmptyEnglish(new LocalizedText(ar: $level), ProficiencyStorageKeys::LANGUAGE_LEVEL)->resolve('en');
            } else {
                $arabic = array_change_key_case(array_flip(ProficiencyStorageKeys::LANGUAGE_LEVEL));
                $level = $arabic[strtolower($level)] ?? $level;
            }
        }

        return $name.($level === '' ? '' : ': '.$level);
    }

    /** @param  list<string>  $varieties */
    private static function displayName(string $code, array $varieties, string $language): string
    {
        [$english, $arabic] = self::words()['names'][$code];
        if ($language === 'en') {
            return trim(implode(' ', array_map(ucfirst(...), $varieties)).' '.$english);
        }

        return trim($arabic.' '.implode(' ', array_map(static fn (string $variety): string => self::VARIETIES[$variety], $varieties)));
    }

    /**
     * @return array{codes: list<string>, varieties: list<string>, level: string, filler: bool, levelOnly: bool}
     *                                                                                                           `codes` is empty unless the whole text is about languages
     */
    private static function analyse(string $text): array
    {
        $words = self::words();
        preg_match_all('/[\p{L}\p{M}\p{N}]+/u', $text, $m);
        $original = $m[0];
        $tokens = array_map(self::normalize(...), $original);
        $codes = $varieties = $levels = [];
        $filler = false;
        $rest = 0;

        for ($i = 0; $i < count($tokens); $i++) {
            // "وإنجليزي": the conjunction is only taken off when the word is unknown with it.
            foreach ([$tokens[$i], self::normalize((string) preg_replace('/^و(?=\p{L}{3})/u', '', $original[$i]))] as $first) {
                for ($length = 3; $length > 0; $length--) {
                    $phrase = implode(' ', [$first, ...array_slice($tokens, $i + 1, $length - 1)]);
                    if ($i + $length <= count($tokens) && isset($words['index'][$phrase])) {
                        $codes[$words['index'][$phrase]] = true;
                        $i += $length - 1;

                        continue 3;
                    }
                }
                if (isset($words['varieties'][$first])) {
                    $varieties[$words['varieties'][$first]] = true;

                    continue 2;
                }
                if (isset($words['levels'][$first])) {
                    $levels[] = $original[$i];

                    continue 2;
                }
                if (isset($words['filler'][$first]) || preg_match('/^\p{N}+$/u', $first) === 1) {
                    $filler = $filler || ! in_array($first, ['modern', 'language'], true);

                    continue 2;
                }
            }
            $rest++;
        }
        $varieties = array_keys($varieties);
        sort($varieties);

        return [
            'codes' => $rest === 0 ? array_map(strval(...), array_keys($codes)) : [],
            'varieties' => $varieties,
            'level' => ucfirst(implode(' ', $levels)),
            'filler' => $filler,
            'levelOnly' => $rest === 0 && $codes === [] && $levels !== [],
        ];
    }

    private static function isLevel(string $text): bool
    {
        return self::analyse($text)['levelOnly'];
    }

    private static function nameOf(LanguageSkill $skill): string
    {
        return $skill->name->en !== '' ? $skill->name->en : $skill->name->ar;
    }

    private static function levelOf(LanguageSkill $skill): string
    {
        return $skill->level->en !== '' ? $skill->level->en : $skill->level->ar;
    }

    private static function wordCount(string $text): int
    {
        return count(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    private static function isArabic(string $text): bool
    {
        return preg_match('/\p{Arabic}/u', $text) === 1;
    }

    private static function normalize(string $word): string
    {
        $word = mb_strtolower((string) preg_replace('/[\p{Mn}\x{0640}]/u', '', $word), 'UTF-8');
        if (! self::isArabic($word)) {
            return $word;
        }
        $word = str_replace(['أ', 'إ', 'آ', 'ٱ', 'ة', 'ى'], ['ا', 'ا', 'ا', 'ا', 'ه', 'ي'], $word);
        $word = (string) preg_replace('/^(?:و?ب?ال)(?=\p{L}{2})/u', '', $word);

        return (string) preg_replace('/(?<=\p{L}{2})يه$/u', 'ي', $word);
    }

    private static function normalizePhrase(string $phrase): string
    {
        preg_match_all('/[\p{L}\p{M}\p{N}]+/u', $phrase, $m);

        return implode(' ', array_map(self::normalize(...), $m[0]));
    }

    private static function words(): array
    {
        if (self::$words !== null) {
            return self::$words;
        }

        $names = require dirname(__DIR__, 2).'/resources/cv/spoken_languages.php';
        $index = [];
        foreach ($names as $code => $all) {
            foreach ($all as $name) {
                $index[self::normalizePhrase($name)] = $code;
            }
        }
        $varieties = [];
        foreach (self::VARIETIES as $english => $arabic) {
            $varieties[$english] = $varieties[self::normalize($arabic)] = $english;
        }
        $set = static fn (array $list): array => array_fill_keys(array_map(self::normalize(...), $list), true);

        return self::$words = ['names' => $names, 'index' => $index, 'varieties' => $varieties, 'levels' => $set(self::LEVELS), 'filler' => $set(self::FILLER)];
    }
}
