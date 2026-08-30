<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\Problem;

use Ajajaj\Api\Problem\DocumentsProblemType;

/**
 * What a `non-scalar-query-parameter` body carries beyond the standard members.
 *
 * Nothing of its own: the offending name is `given.parameter` and the accepted set is
 * `expected.allowed`. Declared so the type appears in the published components with its
 * description — the convention it points a client at is not derivable from the schema, which
 * says `type: string` and cannot say that several values are commas rather than `[]`.
 */
final readonly class NonScalarQueryParameterDocumentation implements DocumentsProblemType
{
    public function typeSlug(): string
    {
        return 'non-scalar-query-parameter';
    }

    public function metadataProperties(): array
    {
        return [];
    }

    public function description(): string
    {
        return 'The request sent a parameter this endpoint accepts as an array — '
            . '`?availability[]=in_stock`, the spelling most HTTP client libraries emit for a '
            . 'list. Every parameter here takes a single value; a parameter that accepts '
            . 'several, such as `availability`, takes them comma-separated. `given.value` is '
            . 'absent on this type alone, because an array has no scalar form to report back.';
    }
}
