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
                'description' => 'The filter that server-side code asked for, such as a '
                    . 'pipeline hook. No query parameter carried it, so it is outside given/expected.',
                'additionalProperties' => true,
                'properties' => [
                    'field' => [
                        'type' => 'string',
                        'description' => 'The name that is not a stored field to filter on.',
                        'example' => 'brand',
                    ],
                ],
            ],
        ];
    }

    public function description(): string
    {
        return 'Server-side code filtered on something that is not a stored field the catalogue '
            . 'offers for it. `expected.allowed` lists those fields.';
    }
}
