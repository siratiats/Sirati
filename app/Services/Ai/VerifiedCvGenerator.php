<?php

namespace App\Services\Ai;

use App\Contracts\CvAiProvider;
use App\Cv\SpokenLanguages;
use App\Services\AtsScoringService;
use Illuminate\Support\Facades\Log;
use Throwable;
use UnexpectedValueException;

/**
 * The one way to get a full CV from the AI (`generate_cv` and `enhance_from_analysis`), used by
 * GenerateCvContentJob and the synchronous path in GeneratedCvController.
 *
 * Draft -> check -> at most one corrective retry -> check again -> keep the better draft -> remove
 * whatever number the user still did not supply -> put back any language they listed and the AI
 * left out. Nothing unsupported is ever returned.
 */
final class VerifiedCvGenerator
{
    public function __construct(private readonly PostGenerationInvariantChecker $checker = new PostGenerationInvariantChecker) {}

    /**
     * @param  array<string, mixed>  $payload
     * @param  bool  $retry  False inside an HTTP request that has no time for a second long call.
     * @param  (callable(): bool)|null  $stillWanted  Asked before paying for the retry.
     * @param  array<string, mixed>  $logContext  Ids only, never CV text.
     * @return array<string, mixed>|null Provider output with a verified `cv_markdown` and `headline`,
     *                                   or null when $stillWanted said no.
     */
    public function generate(
        CvAiProvider $provider,
        array $payload,
        bool $retry = true,
        ?callable $stillWanted = null,
        array $logContext = [],
    ): ?array {
        $enhance = ($payload['mode'] ?? null) === 'enhance_from_analysis';
        $operation = $enhance ? 'enhance_from_analysis' : 'generate_cv';
        $call = static fn (array $data): array => $enhance ? $provider->enhanceFromAnalysis($data) : $provider->generateCv($data);
        [$facts, $experience] = $this->facts($payload, $enhance);

        $output = $this->readable($call($payload));
        if ($this->markdown($output) === '') {
            return $output;
        }
        $issues = $this->issues($output, $payload, $enhance, $facts, $experience);

        if ($retry && $issues['all'] !== []) {
            if ($stillWanted !== null && ! $stillWanted()) {
                return null;
            }
            $counts = ['fabricated_count' => count($issues['fabricated']), 'missing_count' => count($issues['missing'])];
            Log::warning("ai.{$operation}.invariant_retry", [...$logContext, ...$counts]);

            try {
                $second = $this->readable($call([...$payload, '_invariant_corrections' => $issues['all']]));
                if ($this->markdown($second) !== '') {
                    $secondIssues = $this->issues($second, $payload, $enhance, $facts, $experience);
                    // Invented numbers weigh more than dropped ones; on a tie the corrected draft wins.
                    if ([count($secondIssues['fabricated']), count($secondIssues['missing'])] <= array_values($counts)) {
                        $output = $second;
                        $issues = $secondIssues;
                    }
                }
            } catch (Throwable $exception) {
                Log::warning("ai.{$operation}.invariant_retry_failed", [...$logContext, 'error_class' => $exception::class]);
            }
        }

        if ($issues['fabricated'] !== []) {
            $output = $this->removeInvented($output, $facts, $experience, $operation, $logContext);
        }

        $output['cv_markdown'] = SpokenLanguages::restoreInMarkdown(
            (string) $output['cv_markdown'],
            (string) ($payload['languages_input'] ?? ''),
            ($payload['language'] ?? 'ar') === 'en' ? 'en' : 'ar',
        );

        return $output;
    }

    /**
     * @param  array<string, mixed>  $output
     * @param  array<string, mixed>  $payload
     * @return array{fabricated: list<string>, missing: list<string>, all: list<string>}
     */
    private function issues(array $output, array $payload, bool $enhance, string $facts, string $experience): array
    {
        $markdown = $this->markdown($output);
        $missing = $enhance
            ? $this->checker->check($markdown, $payload)['all_missing']
            : $this->checker->checkGeneratedCv($markdown, $payload)['missing_source_metrics'];
        $fabricated = array_map(
            static fn (string $claim): string => PostGenerationInvariantChecker::UNVERIFIED_PREFIX.$claim,
            $this->checker->unsupportedClaims($markdown."\n".$this->headline($output), $facts, $experience),
        );

        return ['fabricated' => $fabricated, 'missing' => $missing, 'all' => array_values(array_unique([...$fabricated, ...$missing]))];
    }

    /**
     * @param  array<string, mixed>  $output
     * @param  array<string, mixed>  $logContext
     * @return array<string, mixed>
     */
    private function removeInvented(array $output, string $facts, string $experience, string $operation, array $logContext): array
    {
        $clean = $this->checker->withoutUnsupportedClaims($this->markdown($output), $facts, $experience);
        if ($clean['markdown'] === '' || $this->checker->unsupportedClaims($clean['markdown'], $facts, $experience) !== []) {
            throw new UnexpectedValueException('AI draft contains numbers the user did not supply.');
        }

        // An empty headline keeps the user's own job title.
        if ($this->checker->unsupportedClaims($this->headline($output), $facts, $experience) !== []) {
            $clean['removed'][] = $this->headline($output);
            $output['headline'] = '';
        }
        Log::warning("ai.{$operation}.unsupported_claims_removed", [...$logContext, 'removed_count' => count($clean['removed'])]);

        return [...$output, 'cv_markdown' => $clean['markdown'], 'removed_claims' => $clean['removed']];
    }

    /**
     * What the user actually told us, and the part of it that dates their work. The job ad and
     * anything the AI wrote earlier (`ai_feedback`, the rewritten summary) are never facts.
     *
     * @param  array<string, mixed>  $payload
     * @return array{0: string, 1: string}
     */
    private function facts(array $payload, bool $enhance): array
    {
        $fields = ['skills_input', 'experience_input', 'education_input', 'certifications_input', 'languages_input', 'projects_input'];
        if (! $enhance) {
            $fields[] = 'summary_input';
        }
        $parts = array_map(static fn (string $field): string => (string) ($payload[$field] ?? ''), $fields);
        $experience = (string) ($payload['experience_input'] ?? '');

        if ($enhance) {
            $context = is_array($payload['enhancement_context'] ?? null) ? $payload['enhancement_context'] : [];
            $resume = (string) ($context['resume_text'] ?? '');
            $answers = is_array($context['gap_answers'] ?? null) ? $context['gap_answers'] : [];
            unset($answers['job_description'], $answers['target_job_title']);
            array_walk_recursive($answers, static function (mixed $value) use (&$parts): void {
                if (is_string($value)) {
                    $parts[] = $value;
                }
            });
            $parts[] = $resume;
            // experience_input is the whole CV here; study years must not count as work.
            $experience = (new AtsScoringService)->extractSections($resume)['experience']['content'] ?? '';
            $experience .= "\n".(is_string($answers['experience_dates'] ?? null) ? $answers['experience_dates'] : '');
        }

        return [implode("\n", array_filter($parts, static fn (string $part): bool => trim($part) !== '')), $experience];
    }

    /**
     * Malformed UTF-8 makes every /u pattern fail, which would let numbers through unchecked.
     *
     * @param  array<string, mixed>  $output
     * @return array<string, mixed>
     */
    private function readable(array $output): array
    {
        foreach (['cv_markdown', 'headline'] as $key) {
            if (is_string($output[$key] ?? null) && ! mb_check_encoding($output[$key], 'UTF-8')) {
                // U+FFFD for each bad byte, as everywhere else AI output is stored.
                $output[$key] = (string) json_decode((string) json_encode($output[$key], JSON_INVALID_UTF8_SUBSTITUTE), true);
            }
        }

        return $output;
    }

    /** @param  array<string, mixed>  $output */
    private function markdown(array $output): string
    {
        return trim(is_string($output['cv_markdown'] ?? null) ? $output['cv_markdown'] : '');
    }

    /** @param  array<string, mixed>  $output */
    private function headline(array $output): string
    {
        return trim(is_scalar($output['headline'] ?? null) ? (string) $output['headline'] : '');
    }
}
