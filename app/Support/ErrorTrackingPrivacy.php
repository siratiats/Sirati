<?php

namespace App\Support;

use Sentry\Event;
use Sentry\Stacktrace;

class ErrorTrackingPrivacy
{
    private const FILTERED = '[Filtered]';

    private const PROTECTED_MESSAGE = 'AI/CV operation failed; payload omitted.';

    /**
     * AI, CV, PDF, and Vault service/job basenames whose payloads may carry candidate PII.
     *
     * @var list<string>
     */
    private const PROTECTED_FILES = [
        'OpenAiCvService.php',
        'ClaudeCvService.php',
        'GeminiCvService.php',
        'DeepInfraCvService.php',
        'GeminiPdfExtractor.php',
        'DocxTextExtractor.php',
        'PdftotextExtractor.php',
        'TesseractPdfExtractor.php',
        'CvTextExtractor.php',
        'CvTemplateRenderer.php',
        'ResumeClassifier.php',
        'AtsScoringService.php',
        'JobMatchApplyService.php',
        'CvImproverApplyService.php',
        'CvImproverSuggestionService.php',
        'VaultStorageService.php',
        'CvMarkdownRenderer.php',
        'LogicalTextMpdf.php',
        'TypstCvPdfRenderer.php',
        'GenerateCvAdviceJob.php',
        'GenerateCvContentJob.php',
        'GenerateJobMatchAdviceJob.php',
        'RenderCvPdfJob.php',
    ];

    /**
     * Directory prefixes covering AI/CV/PDF/Vault services so future files are protected by default.
     *
     * @var list<string>
     */
    private const PROTECTED_PATH_PREFIXES = [
        'app/Services/Ai/',
        'app/Services/Cv/',
        'app/Services/CvImprover/',
        'app/Services/Vault/',
        'app/Services/Pdf/',
    ];

    /**
     * Non-PII trace correlation fields preserved on protected events.
     *
     * @var list<string>
     */
    private const SAFE_TRACE_CONTEXT_KEYS = [
        'trace_id',
        'span_id',
        'parent_span_id',
        'op',
        'status',
        'origin',
    ];

    public static function scrubEvent(Event $event): Event
    {
        $fields = array_fill_keys(
            array_map('strtolower', config('error_tracking.scrub_fields', [])),
            true,
        );

        $protectedAiOrCvEvent = self::isProtectedAiOrCvEvent($event);

        $event->setRequest(
            $protectedAiOrCvEvent
                ? []
                : self::scrub($event->getRequest(), $fields),
        );

        if ($protectedAiOrCvEvent) {
            foreach ($event->getExceptions() as $exception) {
                $exception->setValue(self::PROTECTED_MESSAGE);
                self::clearFrameVars($exception->getStacktrace());
            }

            self::clearFrameVars($event->getStacktrace());

            if ($event->getMessage() !== null
                || $event->getMessageFormatted() !== null
                || $event->getMessageParams() !== []) {
                $event->setMessage(self::PROTECTED_MESSAGE, [], null);
            }

            $event->setBreadcrumb([]);
            $event->setExtra([]);
            $event->setTags([]);
            $event->setUser(null);

            foreach ($event->getContexts() as $name => $context) {
                if ($name === 'trace') {
                    $safe = array_intersect_key($context, array_fill_keys(self::SAFE_TRACE_CONTEXT_KEYS, true));
                    $event->setContext($name, $safe !== [] ? $safe : ['omitted' => self::FILTERED]);

                    continue;
                }

                $redacted = self::redactValues($context);
                if ($redacted !== []) {
                    $event->setContext($name, $redacted);
                }
            }

            if ($event->getTransaction() !== null) {
                $event->setTransaction(self::FILTERED);
            }

            $event->setSpans([]);

            return $event;
        }

        $event->setExtra(self::scrub($event->getExtra(), $fields));
        $event->setTags(self::scrub($event->getTags(), $fields));

        foreach ($event->getContexts() as $name => $context) {
            $event->setContext($name, self::scrub($context, $fields));
        }

        foreach ($event->getSpans() as $span) {
            $data = $span->getData();
            if ($data !== []) {
                $span->setData(self::scrub($data, $fields));
            }

            $tags = $span->getTags();
            if ($tags !== []) {
                $span->setTags(self::scrub($tags, $fields));
            }
        }

        return $event;
    }

    public static function scrubTransaction(Event $transaction): Event
    {
        return self::scrubEvent($transaction);
    }

    private static function clearFrameVars(?Stacktrace $stacktrace): void
    {
        if ($stacktrace === null) {
            return;
        }

        foreach ($stacktrace->getFrames() as $frame) {
            $frame->setVars([]);
        }
    }

    private static function isProtectedAiOrCvEvent(Event $event): bool
    {
        $pathFragments = config('error_tracking.protected_path_fragments', []);
        $url = (string) ($event->getRequest()['url'] ?? '');
        $transaction = (string) ($event->getTransaction() ?? '');

        foreach ($pathFragments as $path) {
            if ($path !== '' && (str_contains($url, $path) || str_contains($transaction, $path))) {
                return true;
            }
        }

        if ($transaction !== '') {
            foreach (self::PROTECTED_FILES as $file) {
                $symbol = pathinfo($file, PATHINFO_FILENAME);
                if ($symbol !== '' && str_contains($transaction, $symbol)) {
                    return true;
                }
            }
        }

        foreach ($event->getExceptions() as $exception) {
            if (self::stacktraceTouchesProtectedFile($exception->getStacktrace())) {
                return true;
            }
        }

        return self::stacktraceTouchesProtectedFile($event->getStacktrace());
    }

    private static function stacktraceTouchesProtectedFile(?Stacktrace $stacktrace): bool
    {
        if ($stacktrace === null) {
            return false;
        }

        foreach ($stacktrace->getFrames() as $frame) {
            foreach ([$frame->getFile(), $frame->getAbsoluteFilePath() ?? ''] as $rawPath) {
                if ($rawPath === '') {
                    continue;
                }

                $path = str_replace('\\', '/', $rawPath);

                foreach (self::PROTECTED_PATH_PREFIXES as $prefix) {
                    if (str_contains($path, '/'.$prefix) || str_starts_with($path, $prefix)) {
                        return true;
                    }
                }

                foreach (self::PROTECTED_FILES as $file) {
                    if ($path === $file || str_ends_with($path, '/'.$file)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string|int, mixed>  $value
     * @return array<string|int, mixed>
     */
    private static function redactValues(array $value): array
    {
        foreach ($value as $key => $item) {
            $value[$key] = is_array($item) ? self::redactValues($item) : self::FILTERED;
        }

        return $value;
    }

    /**
     * @param  array<string|int, mixed>  $value
     * @param  array<string, bool>  $fields
     * @return array<string|int, mixed>
     */
    private static function scrub(array $value, array $fields): array
    {
        foreach ($value as $key => $item) {
            if (is_string($key) && isset($fields[strtolower($key)])) {
                $value[$key] = self::FILTERED;

                continue;
            }

            if (is_array($item)) {
                $value[$key] = self::scrub($item, $fields);
            }
        }

        return $value;
    }
}
