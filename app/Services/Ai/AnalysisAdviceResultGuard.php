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

        $summary = $feedback['executive_summary'] ?? $feedback['summary'] ?? null;
        $hasSummary = is_string($summary) && trim($summary) !== '';

        $priorities = $feedback['top_priorities'] ?? $feedback['recommendations'] ?? null;
        $hasPriorities = false;
        if (is_array($priorities)) {
            foreach ($priorities as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $hasPriorities = true;
                    break;
                }
            }
        }

        if (! $hasSummary && ! $hasPriorities) {
            throw new UnexpectedValueException('AI analysis advice response lacked executive_summary and top_priorities.');
        }

        return $feedback;
    }
}
