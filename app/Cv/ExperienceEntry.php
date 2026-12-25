<?php

namespace App\Cv;

use JsonSerializable;

final readonly class ExperienceEntry implements JsonSerializable
{
    /**
     * @param  list<LocalizedText>  $bullets
     */
    public function __construct(
        public LocalizedText $company = new LocalizedText,
        public LocalizedText $title = new LocalizedText,
        public LocalizedText $location = new LocalizedText,
        public ?string $startDate = null,
        public ?string $endDate = null,
        public bool $isCurrent = false,
        public array $bullets = [],
        public LocalizedText $narrative = new LocalizedText,
        public ?string $id = null,
    ) {}

    /**
     * @param  array<string, mixed>  $value
     */
    public static function fromArray(array $value): self
    {
        return new self(
            company: LocalizedText::fromArray($value['company'] ?? null),
            title: LocalizedText::fromArray($value['title'] ?? null),
            location: LocalizedText::fromArray($value['location'] ?? null),
            startDate: self::nullableString($value['start_date'] ?? null),
            endDate: self::nullableString($value['end_date'] ?? null),
            isCurrent: (bool) ($value['is_current'] ?? false),
            bullets: self::texts($value['bullets'] ?? []),
            narrative: LocalizedText::fromArray($value['narrative'] ?? null),
            id: isset($value['id']) ? (string) $value['id'] : null,
        );
    }

    /**
     * @return list<string>
     */
    public function missingTranslations(string $prefix): array
    {
        $paths = array_values(array_filter([
            self::gap($prefix.'.company', $this->company),
            self::gap($prefix.'.title', $this->title),
            self::gap($prefix.'.location', $this->location),
            self::gap($prefix.'.narrative', $this->narrative),
        ]));

        foreach ($this->bullets as $index => $bullet) {
            $gap = self::gap($prefix.'.bullets.'.$index, $bullet);
            if ($gap !== null) {
                $paths[] = $gap;
            }
        }

        return $paths;
    }

    /**
     * "Title | Company | Location | Start – End", then the details and "- " bullets: the layout
     * LegacySectionParser reads back, so dates and bullets survive a round trip and are scored.
     */
    public function resolveNarrative(string $language): string
    {
        $header = implode(' | ', array_filter([
            $this->title->resolve($language),
            $this->company->resolve($language),
            $this->location->resolve($language),
            CvDocument::displayDateRange($this->startDate, $this->endDate, $this->isCurrent, $language),
        ], fn (string $part) => trim($part) !== ''));

        $parts = array_values(array_filter([
            $header,
            $this->narrative->resolve($language),
            ...array_map(function (LocalizedText $bullet) use ($language): string {
                $text = trim($bullet->resolve($language));

                return $text === '' ? '' : '- '.$text;
            }, $this->bullets),
        ], fn (string $part) => $part !== ''));

        return implode("\n", $parts);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'company' => $this->company->toArray(),
            'title' => $this->title->toArray(),
            'location' => $this->location->toArray(),
            'start_date' => $this->startDate,
            'end_date' => $this->endDate,
            'is_current' => $this->isCurrent,
            'bullets' => array_map(fn (LocalizedText $bullet) => $bullet->toArray(), $this->bullets),
            'narrative' => $this->narrative->toArray(),
        ];

        if ($this->id !== null) {
            $data['id'] = $this->id;
        }

        return $data;
    }

    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * @return list<LocalizedText>
     */
    private static function texts(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $texts = [];
        foreach ($value as $item) {
            $text = LocalizedText::fromArray($item);
            if (! $text->isEmpty()) {
                $texts[] = $text;
            }
        }

        return $texts;
    }

    private static function nullableString(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private static function gap(string $path, LocalizedText $text): ?string
    {
        $missing = $text->missingCounterpart();

        return $missing === null ? null : $path.'.'.$missing;
    }
}
