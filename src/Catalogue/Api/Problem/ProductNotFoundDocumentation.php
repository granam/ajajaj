<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\Problem;

use Ajajaj\Api\Problem\DocumentsProblemType;
use Ajajaj\Catalogue\Api\Exceptions\ProductNotFound;

/**
 * What a `product-not-found` body carries beyond the standard members.
 *
 * Lives in the catalogue because `product` is the catalogue's word. Core's ProblemSchema
 * documents the envelope and the given/expected vocabulary and knows nothing about products,
 * so adding a module here never means editing a file in Ajajaj\Api.
 */
readonly class ProductNotFoundDocumentation implements DocumentsProblemType
{
    public function documentedException(): string
    {
        return ProductNotFound::class;
    }

    public function metadataProperties(): array
    {
        return [
            'product' => [
                'type' => 'object',
                'description' => 'The product that was looked for. Neither input nor rule — it '
                    . 'identifies what was sought rather than a value that failed a check — so '
                    . 'it sits outside given/expected. Nested rather than flattened to '
                    . '`productCode`, so `code` is qualified by the object holding it and cannot '
                    . 'be read as a status or error code.',
                'additionalProperties' => true,
                'properties' => [
                    'code' => [
                        'type' => 'string',
                        'description' => 'The product code from the request path.',
                        'example' => '1560',
                    ],
                ],
            ],
        ];
    }

    public function description(): string
    {
        return 'No product exists with the code given in the request path.';
    }
}
