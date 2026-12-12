<?php

namespace App\Services\Ats;

use App\Cv\CvDocument;
use App\Services\AtsScoringService;

final readonly class ScoreInput
{
    public function __construct(
        public string $resumeText,
        public string $targetJobTitle,
        public ?string $categoryHint = null,
        public ?string $jobDescription = null,
        public string $scorerVersion = AtsScoringService::SCORER_VERSION,
    ) {}

    /**
     * Compose a canonical full-text CV representation with identity header + body markdown.
     *
     * Used across GeneratedCvController, GenerateCvContentJob, and AtsScoringService::scoreDocument()
     * so every scoring path evaluates the exact same text representation as a re-scanned CV.
     */
    public static function composeWithIdentityHeader(
        string $bodyMarkdown,
        ?string $fullName,
        ?string $headline,
        ?string $email = null,
        ?string $phone = null,
        ?string $linkedin = null,
        ?string $location = null,
    ): string {
        $contactLine = implode(' | ', array_values(array_filter(
            array_map(static fn (?string $part): string => trim((string) $part), [$email, $phone, $linkedin, $location]),
            static fn (string $part): bool => $part !== '',
        )));

        $blocks = array_values(array_filter([
            trim((string) $fullName),
            trim((string) $headline),
            $contactLine,
            trim($bodyMarkdown),
        ], static fn (string $part): bool => $part !== ''));

        return implode("\n\n", $blocks);
    }

    public static function fromMarkdownWithIdentity(
        string $bodyMarkdown,
        string $targetJobTitle,
        ?string $fullName = null,
        ?string $email = null,
        ?string $phone = null,
        ?string $linkedin = null,
        ?string $location = null,
        ?string $categoryHint = null,
        ?string $jobDescription = null,
        ?string $headline = null,
    ): self {
        $resolvedHeadline = $headline !== null ? $headline : $targetJobTitle;
        $text = self::composeWithIdentityHeader(
            bodyMarkdown: $bodyMarkdown,
            fullName: $fullName,
            headline: $resolvedHeadline,
            email: $email,
            phone: $phone,
            linkedin: $linkedin,
            location: $location,
        );

        return new self(
            resumeText: $text,
            targetJobTitle: $targetJobTitle,
            categoryHint: $categoryHint,
            jobDescription: $jobDescription,
        );
    }

    public static function fromCvDocument(
        CvDocument $document,
        ?string $categoryHint = null,
        ?string $jobDescription = null,
    ): self {
        $resolved = $document->resolve();
        $jobTitle = $resolved->headline !== '' ? $resolved->headline : $resolved->fullName;

        return self::fromMarkdownWithIdentity(
            bodyMarkdown: $resolved->toMarkdown(),
            targetJobTitle: $jobTitle,
            fullName: $resolved->fullName,
            email: $resolved->email,
            phone: $resolved->phone,
            linkedin: $resolved->linkedin,
            location: $resolved->location,
            categoryHint: $categoryHint,
            jobDescription: $jobDescription,
            headline: $resolved->headline,
        );
    }
}
