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
            'Do not invent employers, degrees, dates, metrics, or certifications.',
            'Make the CV concise, keyword-rich, and ATS readable.',
            'When generating an English CV (language: en), all generated content must be strictly in English with no inline Arabic script or terms; express bilingual ability in English.',
            'Strict output budget:',
            'headline must be <= '.self::MAX_HEADLINE_WORDS.' words;',
            'cv_markdown experience bullets must be punchy, quantified 1-line ATS achievements without bloated filler prose;',
            'ats_notes and missing_information must each contain at most '.self::MAX_AUXILIARY_ITEMS.' short, high-signal items of <= '.self::MAX_AUXILIARY_WORDS.' words each ([] when none, zero paragraph explanations).',
        ]);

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

        return "Generate an ATS-friendly CV template from these form inputs.\n\nInput JSON:\n"
            .json_encode($data, JSON_UNESCAPED_UNICODE)
            ."\n\nReturn JSON with keys:\n"
            ."- cv_markdown (string): complete CV only; do not repeat its sections in other keys.\n"
            ."- headline (string): concise target role headline (<= {$maxHeadlineWords} words).\n"
            ."- ats_notes (array of strings): at most {$maxItems} short, high-signal items (<= {$maxWords} words each); [] when none; no verbose explanations.\n"
            ."- missing_information (array of strings): at most {$maxItems} short missing-fact items (<= {$maxWords} words each); [] when none; no verbose explanations.\n\n"
            .CvMarkdownFormat::instructions();
    }
}
