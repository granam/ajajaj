<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\Problem;

use Ajajaj\Api\Problem\DocumentsProblemType;

/**
 * What an `unknown-filter-field` body carries beyond the standard members.
 */
readonly class UnknownFilterFieldDocumentation implements DocumentsProblemType
{
    public function typeSlug(): string
    {
        return 'unknown-filter-field';
    }

    public function metadataProperties(): array
    {
        return [
            'filter' => [
                'type' => 'object',
                'description' => 'The filter that was asked for. It is outside given/expected '
                    . 'because no query parameter carried it.',
                'additionalProperties' => true,
                'properties' => [
                    'field' => [
                        'type' => 'string',
                        'description' => 'The field the catalogue cannot filter by.',
                        'example' => 'brand',
                    ],
                ],
            ],
        ];
    }

    public function description(): string
    {
        return 'The catalogue cannot filter by this field. `expected.allowed` lists the fields it can.';
    }
}
