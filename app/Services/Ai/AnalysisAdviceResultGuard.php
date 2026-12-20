<?php

namespace App\Services\Ai;

use UnexpectedValueException;

/**
 * Validates provider output for `analysis_advice` before caching or persisting
 * `AiStatus::Completed`, preventing empty/malformed payloads from poisoning
 * the cache or reaching users.
 *
 * Requires at least one actionable core field (`executive_summary` non-blank
 * string OR `top_priorities` non-empty list with at least one non-blank item);
 * optional fields like `bullet_improvements` may legitimately be empty for CVs
 * without bulleted experience.
 *
 * Provider aliases (`summary`, `recommendations`) are resolved to the first
 * usable value and written back under the canonical keys so downstream
 * consumers (which only read canonical keys) never see a blank primary key
 * shadowing a real fallback value.
 */
final class AnalysisAdviceResultGuard
{
    /**
     * @param  array<string, mixed>  $feedback
     * @return array<string, mixed>
     */
    public static function enforce(array $feedback): array
    {
        if ($feedback === []) {
            throw new UnexpectedValueException('AI analysis advice response was empty.');
        }

        $summary = null;
        foreach (['executive_summary', 'summary'] as $key) {
            $candidate = $feedback[$key] ?? null;
            if (is_string($candidate) && trim($candidate) !== '') {
                $summary = $candidate;
                break;
            }
        }

        $priorities = null;
        foreach (['top_priorities', 'recommendations'] as $key) {
            $candidate = $feedback[$key] ?? null;
            if (is_array($candidate) && self::hasNonBlankString($candidate)) {
                $priorities = $candidate;
                break;
            }
        }

        if ($summary === null && $priorities === null) {
            throw new UnexpectedValueException('AI analysis advice response lacked executive_summary and top_priorities.');
        }

        if ($summary !== null) {
            $feedback['executive_summary'] = $summary;
        }
        if ($priorities !== null) {
            $feedback['top_priorities'] = $priorities;
        }

        return $feedback;
    }

    /** @param  array<array-key, mixed>  $items */
    private static function hasNonBlankString(array $items): bool
    {
        foreach ($items as $item) {
            if (is_string($item) && trim($item) !== '') {
                return true;
            }
        }

        return false;
    }
}
