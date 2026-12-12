<?php

namespace App\Services\Ai\Schemas;

/**
 * Structured-output schema for dedicated CV enhancement from an existing ATS analysis
 * (`enhance_from_analysis`).
 */
final class EnhanceFromAnalysisSchema
{
    public const NAME = 'enhance_from_analysis';

    public const MAX_TOKENS = 8192;

    /**
     * @return array{type: string, json_schema: array{name: string, strict: true, schema: array<string, mixed>}}
     */
    public static function responseFormat(): array
    {
        return [
            'type' => 'json_schema',
            'json_schema' => [
                'name' => self::NAME,
                'strict' => true,
                'schema' => self::schema(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => [
                'cv_markdown',
                'headline',
                'ats_notes',
                'missing_information',
                'preserved_facts',
                'added_facts',
            ],
            'properties' => [
                'cv_markdown' => ['type' => 'string'],
                'headline' => ['type' => 'string'],
                'ats_notes' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                ],
                'missing_information' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                ],
                'preserved_facts' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                ],
                'added_facts' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                ],
            ],
        ];
    }
}
