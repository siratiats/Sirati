<?php

namespace App\Services\Ai\Prompts;

use InvalidArgumentException;

final class EnhanceCvFieldSystemPrompt
{
    public static function for(string $field, string $language = 'ar'): string
    {
        $isEnglish = $language === 'en';

        $guidance = match ($field) {
            'experience' => implode("\n", [
                $isEnglish
                    ? 'Convert duties into concise achievements starting with strong English past-tense action verbs (e.g. Led, Built, Designed, Reduced, Improved).'
                    : 'Convert duties into achievements using strong Arabic past-tense action verbs such as قدت، طورت، أنشأت، أدرت، رفعت، خفضت.',
                'Preserve EVERY entry header line verbatim in exact format "Title | Company | City | Start – End" (or "### Title | Company | City | Start – End"). Never merge, drop, rename, or reorder job headers or dates; rewrite only the bullets underneath.',
                'Keep each bullet to one line. Quantify ONLY when the draft already contains that number.',
            ]),
            'skills' => implode("\n", [
                'Return a clean, flat comma-separated list of skills (no category headings, no colons, no bullet lists, and no "Technical Skills:" labels).',
                'Align wording to the target role using only concrete skills supported by the draft, removing context-free generic filler such as teamwork or العمل الجماعي.',
            ]),
            'summary' => 'Produce 3–5 role-focused lines using only facts in this draft. Do not infer facts from an empty or unstated field.',
            'education' => 'Normalize degree, institution, field, and years into a consistent order. Include only values present in the draft.',
            'certifications' => 'Normalize certification name and issuer. Never invent an issuing body.',
            default => throw new InvalidArgumentException("Unsupported CV field: {$field}"),
        };

        $parts = [
            'You improve one field of an ATS-friendly CV. Return only the required JSON shape.',
            'Rewrite ONLY what the user wrote. Never add employers, job titles, dates, durations, metrics, percentages, certifications, institutions, or technologies that are not present in the draft. If a strong CV would normally include such a detail and it is absent, do NOT invent a placeholder or plausible value—list the specific fact in missing_facts for the user to supply.',
            $guidance,
        ];

        if (! $isEnglish) {
            $parts[] = ArabicRegisterRules::section();
        }

        return implode("\n\n", $parts);
    }
}
