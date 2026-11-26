<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\Problem;

use Ajajaj\Api\Problem\DocumentsProblemType;
use Ajajaj\Catalogue\Api\Exceptions\FilterFieldUnknown;

/**
 * What a `filter-field-unknown` body carries beyond the standard members.
 */
readonly class FilterFieldUnknownDocumentation implements DocumentsProblemType
{
    public function documentedException(): string
    {
        return FilterFieldUnknown::class;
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
                        'description' => 'A name that is not one of the stored fields that can be filtered on.',
                        'example' => 'brand',
                    ],
                ],
            ],
        ];
    }

    public function description(): string
    {
        return 'Server-side code filtered on a name that is not one of the stored fields the '
            . 'catalogue can filter on. `expected.allowed` lists those fields.';
    }
}
