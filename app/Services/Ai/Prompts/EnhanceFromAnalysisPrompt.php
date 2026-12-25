<?php

namespace App\Services\Ai\Prompts;

use App\Services\Ai\PostGenerationInvariantChecker;

/**
 * Shared system and user prompts for dedicated CV enhancement from an ATS analysis
 * (`enhance_from_analysis`).
 *
 * Changing any prompt text here requires bumping CachedCvAiProvider::PROMPT_VERSION.
 */
final class EnhanceFromAnalysisPrompt
{
    public const MAX_AUXILIARY_ITEMS = 4;

    public const MAX_AUXILIARY_WORDS = 12;

    public const MAX_HEADLINE_WORDS = 10;

    public static function systemPrompt(bool $appendJsonObjectContract = false): string
    {
        $prompt = implode(' ', [
            'You are an expert Arabic and English ATS CV enhancement writer.',
            'Return only valid JSON.',
            'Transform and upgrade the candidate\'s existing CV truthfully using the ATS analysis weaknesses, AI advice, target job description, and any user-supplied gap_answers.',
            'NEVER invent employers, degrees, dates, metrics, certifications, or skills not present in the source CV or gap_answers.',
            'NEVER drop existing factual metrics, percentages, numbers, dates, employers, certifications, or strong achievements from the source CV.',
            'Keep 5-7 punchy, quantified 1-line ATS bullets for main/recent roles (and 3-5 for earlier roles) without generic filler prose.',
            'Align the headline, job title framing, and all section headings strictly to the requested CV language (language: ar or en).',
            'When language is en, all generated content must be strictly in English with no inline Arabic script or terms; express bilingual ability in English.',
            'Integrate every user-supplied gap answer (LinkedIn URL, employment dates, metric answers, confirmed keywords) cleanly into the appropriate CV sections.',
            'Strict output budget:',
            'headline must be <= '.self::MAX_HEADLINE_WORDS.' words;',
            'ats_notes, missing_information, preserved_facts, and added_facts must each contain concise high-signal items of <= '.self::MAX_AUXILIARY_WORDS.' words each (max '.self::MAX_AUXILIARY_ITEMS.' items per array; [] when none).',
        ]);

        if (! $appendJsonObjectContract) {
            return $prompt;
        }

        return $prompt."\n\nYou MUST return a valid JSON object with keys: cv_markdown string, headline string, ats_notes array of strings, missing_information array of strings, preserved_facts array of strings, added_facts array of strings. No markdown fences or prose outside JSON.";
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function userPrompt(array $data): string
    {
        $missingInvariants = is_array($data['_invariant_corrections'] ?? null)
            ? array_values(array_filter(array_map('strval', $data['_invariant_corrections'])))
            : [];

        $payload = $data;
        unset($payload['_invariant_corrections']);

        $maxItems = self::MAX_AUXILIARY_ITEMS;
        $maxWords = self::MAX_AUXILIARY_WORDS;
        $maxHeadlineWords = self::MAX_HEADLINE_WORDS;

        $prompt = "Enhance this candidate's existing CV using the ATS analysis findings and user-supplied gap answers.\n\nInput JSON:\n"
            .json_encode($payload, JSON_UNESCAPED_UNICODE)
            ."\n\nReturn JSON with keys:\n"
            ."- cv_markdown (string): complete enhanced CV preserving every existing factual metric, date, employer, and all user-supplied gap_answers; 5-7 punchy bullets for primary roles.\n"
            ."- headline (string): concise target role headline in the target CV language (<= {$maxHeadlineWords} words).\n"
            ."- ats_notes (array of strings): at most {$maxItems} concise improvements made (<= {$maxWords} words each); [] when none.\n"
            ."- missing_information (array of strings): at most {$maxItems} remaining factual gaps still not supplied (<= {$maxWords} words each); [] when none.\n"
            ."- preserved_facts (array of strings): key source metrics/dates/achievements preserved from the original CV (<= {$maxWords} words each).\n"
            ."- added_facts (array of strings): user-supplied gap_answers integrated into the CV (<= {$maxWords} words each); [] when none.\n\n"
            .CvMarkdownFormat::instructions();

        $pivot = data_get($payload, 'enhancement_context.career_pivot');
        if (is_array($pivot) && ($pivot['is_pivot'] ?? false) === true) {
            $sourceLabel = (string) ($pivot['source_label_en'] ?? $pivot['source_category'] ?? 'previous domain');
            $targetLabel = (string) ($pivot['target_label_en'] ?? $pivot['target_category'] ?? 'target domain');
            $prompt .= "\n\nCAREER-PIVOT BRIDGING MODE ({$sourceLabel} -> {$targetLabel}):\n"
                ."- Write a bridging Professional Summary connecting the candidate's degree/credentials and confirmed transferable skills to the target {$targetLabel} role.\n"
                ."- Foreground target-relevant credentials, education, certifications, training, and projects prominently.\n"
                ."- Reframe existing {$sourceLabel} role accomplishments using honest {$targetLabel} vocabulary and transferable outcomes WITHOUT ever fabricating target-role employment, job titles, dates, or metrics.";
        }

        // An invented number must be removed; listing it among the facts to include would demand it.
        $prefix = PostGenerationInvariantChecker::UNVERIFIED_PREFIX;
        $invented = array_values(array_filter($missingInvariants, static fn (string $issue): bool => str_starts_with($issue, $prefix)));
        $missingInvariants = array_values(array_diff($missingInvariants, $invented));

        if ($invented !== []) {
            $prompt .= "\n\nCRITICAL CORRECTION REQUIRED (previous draft invented numbers):\n"
                ."These numbers are NOT in the source CV or gap_answers. Remove every one of them and do not replace them with other numbers:\n- "
                .implode("\n- ", array_map(static fn (string $issue): string => substr($issue, strlen($prefix)), $invented));
        }

        if ($missingInvariants !== []) {
            $prompt .= "\n\nCRITICAL CORRECTION REQUIRED (previous draft dropped required facts):\n"
                ."You MUST include every single one of these verified facts/metrics/keywords in cv_markdown without omitting them:\n- "
                .implode("\n- ", $missingInvariants);
        }

        return $prompt;
    }
}
