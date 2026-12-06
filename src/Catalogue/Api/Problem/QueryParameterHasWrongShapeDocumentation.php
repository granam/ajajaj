<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\Problem;

use Ajajaj\Api\Problem\DocumentsProblemType;
use Ajajaj\Catalogue\Api\QueryParameter\Exceptions\QueryParameterHasWrongShape;

/**
 * What a `query-parameter-has-wrong-shape` body carries beyond the standard members.
 *
 * `expected.parameter` is its own: the accepted spelling of the same parameter, which is the
 * whole remedy and is not derivable from `expected.allowed` without knowing the convention.
 * Declared so a client reading the documentation can find the error before receiving it.
 */
readonly class QueryParameterHasWrongShapeDocumentation implements DocumentsProblemType
{
    public function documentedException(): string
    {
        return QueryParameterHasWrongShape::class;
    }

    public function metadataProperties(): array
    {
        return [
            'expected' => [
                'type' => 'object',
                'properties' => [
                    'parameter' => [
                        'type' => 'string',
                        'description' => 'The accepted spelling of the parameter that was sent, '
                            . 'which is the remedy: a name ending in `[]` takes several values '
                            . 'and one without takes exactly one.',
                    ],
                ],
            ],
        ];
    }

    public function description(): string
    {
        return 'The request sent a parameter this endpoint accepts in the wrong shape — a list '
            . 'where one value belongs, or one value where a list does. This API spells a '
            . 'multi-value parameter with a `[]` suffix on the name and repeats it per value '
            . '(`?availability[]=in_stock&availability[]=on_backorder`); every other parameter '
            . 'takes exactly one value and refuses a list. Both directions are refused rather '
            . 'than one being merely preferred, so a published name describes exactly one '
            . 'shape. A wrong spelling hidden by another value of the same name, and a name '
            . 'nested too deep for the server to parse, are refused only where the server checks '
            . 'for lost query input, by default only in development and test. `given.value` '
            . 'is absent on this type, because half its cases carry an array and no scalar '
            . 'faithfully stands for one.';
    }
}
