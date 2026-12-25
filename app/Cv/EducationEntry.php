<?php

namespace App\Cv;

use JsonSerializable;

final readonly class EducationEntry implements JsonSerializable
{
    public function __construct(
        public LocalizedText $institution = new LocalizedText,
        public LocalizedText $degree = new LocalizedText,
        public LocalizedText $field = new LocalizedText,
        public ?string $startDate = null,
        public ?string $endDate = null,
        public bool $isCurrent = false,
        public LocalizedText $narrative = new LocalizedText,
        public ?string $id = null,
    ) {}

    /**
     * @param  array<string, mixed>  $value
     */
    public static function fromArray(array $value): self
    {
        $isCurrent = (bool) ($value['is_current'] ?? false);

        return new self(
            institution: LocalizedText::fromArray($value['institution'] ?? null),
            degree: LocalizedText::fromArray($value['degree'] ?? null),
            field: LocalizedText::fromArray($value['field_of_study'] ?? $value['field'] ?? null),
            startDate: self::nullableString($value['start_date'] ?? null),
            endDate: $isCurrent ? null : self::nullableString($value['graduation_date'] ?? $value['end_date'] ?? null),
            isCurrent: $isCurrent,
            narrative: LocalizedText::fromArray($value['narrative'] ?? null),
            id: isset($value['id']) ? (string) $value['id'] : null,
        );
    }

    /**
     * @return list<string>
     */
    public function missingTranslations(string $prefix): array
    {
        return array_values(array_filter([
            self::gap($prefix.'.institution', $this->institution),
            self::gap($prefix.'.degree', $this->degree),
            self::gap($prefix.'.field', $this->field),
            self::gap($prefix.'.narrative', $this->narrative),
        ]));
    }

    public function resolveNarrative(string $language): string
    {
        $notEmpty = fn (string $part): bool => trim($part) !== '';
        $header = implode(' | ', array_filter([
            implode(' - ', array_filter([$this->degree->resolve($language), $this->field->resolve($language)], $notEmpty)),
            $this->institution->resolve($language),
            CvDocument::displayDateRange($this->startDate, $this->endDate, $this->isCurrent, $language),
        ], $notEmpty));

        $parts = array_values(array_filter([$header, $this->narrative->resolve($language)], $notEmpty));

        return implode("\n", $parts);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'institution' => $this->institution->toArray(),
            'degree' => $this->degree->toArray(),
            'field' => $this->field->toArray(),
            'field_of_study' => $this->field->toArray(),
            'start_date' => $this->startDate,
            'end_date' => $this->endDate,
            'graduation_date' => $this->endDate,
            'is_current' => $this->isCurrent,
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
