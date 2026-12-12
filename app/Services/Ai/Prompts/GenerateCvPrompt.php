<?php

namespace App\Services\Ai\Prompts;

/**
 * Shared system and user prompts for full CV generation (`generate_cv`).
 *
 * Enforces a strict output "Token Diet" across all providers (OpenAI, Claude,
 * DeepInfra) so decode latency is spent on high-value CV content rather than
 * verbose commentary in auxiliary JSON arrays.
 *
 * Changing any prompt text here requires bumping CachedCvAiProvider::PROMPT_VERSION.
 */
final class GenerateCvPrompt
{
    public const MAX_AUXILIARY_ITEMS = 3;

    public const MAX_AUXILIARY_WORDS = 12;

    public const MAX_HEADLINE_WORDS = 10;

    public static function systemPrompt(bool $appendJsonObjectContract = false): string
    {
        $prompt = implode(' ', [
            'You are an expert CV writer for Arabic and English ATS-friendly resumes.',
            'Return only valid JSON.',
            'Use only the user-provided facts.',
            'Do not invent employers, degrees, dates, metrics, languages, or certifications.',
            'Make the CV concise, keyword-rich, and ATS readable.',
            'For Arabic CVs (language: ar), start experience achievements with strong active past-tense Arabic verbs such as قدت، طورت، صممت، أنشأت، أدرت، رفعت، خفضت while keeping every fact grounded in the user input.',
            'For English CVs (language: en), all generated content must be strictly in English with no inline Arabic script or terms; only state languages explicitly supplied in the input.',
            'Strict output budget:',
            'headline must be <= '.self::MAX_HEADLINE_WORDS.' words;',
            'cv_markdown experience bullets must be punchy 1-line ATS achievements based strictly on user-provided facts; quantify ONLY with numbers present in the user inputs;',
            'ats_notes and missing_information must each contain at most '.self::MAX_AUXILIARY_ITEMS.' short, high-signal items of <= '.self::MAX_AUXILIARY_WORDS.' words each ([] when none, zero paragraph explanations).',
        ])."\n\n".ArabicRegisterRules::section();

        if (! $appendJsonObjectContract) {
            return $prompt;
        }

        return $prompt."\n\nYou MUST return a valid JSON object with keys: cv_markdown string, headline string, ats_notes array of strings, missing_information array of strings. No markdown fences or prose outside JSON.";
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function userPrompt(array $data): string
    {
        $maxItems = self::MAX_AUXILIARY_ITEMS;
        $maxWords = self::MAX_AUXILIARY_WORDS;
        $maxHeadlineWords = self::MAX_HEADLINE_WORDS;

        $corrections = is_array($data['_invariant_corrections'] ?? null)
            ? array_values(array_filter(array_map('strval', $data['_invariant_corrections'])))
            : [];
        $cleanData = array_filter(
            $data,
            static fn (string|int $key): bool => ! str_starts_with((string) $key, '_'),
            ARRAY_FILTER_USE_KEY,
        );

        $correctionBlock = '';
        if ($corrections !== []) {
            $correctionBlock = "\n\n[CORRECTION REQUIRED]\n"
                ."Your previous draft violated strict factuality invariants:\n- "
                .implode("\n- ", $corrections)
                ."\nRegenerate the JSON so that ZERO unverified numbers/metrics are invented and ALL factual user metrics are preserved accurately.\n";
        }

        return "Generate an ATS-friendly CV template from these form inputs.\n\nInput JSON:\n"
            .json_encode($cleanData, JSON_UNESCAPED_UNICODE)
            .$correctionBlock
            ."\n\nReturn JSON with keys:\n"
            ."- cv_markdown (string): complete CV only; do not repeat its sections in other keys.\n"
            ."- headline (string): concise target role headline (<= {$maxHeadlineWords} words).\n"
            ."- ats_notes (array of strings): at most {$maxItems} short, high-signal items (<= {$maxWords} words each); [] when none; no verbose explanations.\n"
            ."- missing_information (array of strings): at most {$maxItems} short missing-fact items (<= {$maxWords} words each); [] when none; no verbose explanations.\n\n"
            .CvMarkdownFormat::instructions();
    }
}
