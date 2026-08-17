<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\Problem;

use Ajajaj\Api\Problem\DocumentsProblemType;

/**
 * What an `unknown-query-parameter` body carries beyond the standard members.
 *
 * Nothing of its own: the offending name is `given.parameter` and the accepted set is
 * `expected.allowed`, both part of the core vocabulary. Declared anyway so the type appears
 * in the published components with its description — a client reading the documentation
 * should be able to find every error it can receive, including the ones whose metadata the
 * envelope already describes.
 */
final readonly class UnknownQueryParameterDocumentation implements DocumentsProblemType
{
    public function typeSlug(): string
    {
        return 'unknown-query-parameter';
    }

    public function metadataProperties(): array
    {
        return [];
    }

    public function description(): string
    {
        return 'The request named a query parameter this endpoint does not accept. '
            . 'Unknown parameters are refused rather than ignored, so a typo cannot silently '
            . 'return an answer to a different question — `expected.allowed` lists every '
            . 'accepted name. Note that parameter names are case-sensitive.';
    }
}
