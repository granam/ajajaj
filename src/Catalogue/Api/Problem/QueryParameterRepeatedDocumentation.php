<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\Problem;

use Ajajaj\Api\Problem\DocumentsProblemType;
use Ajajaj\Catalogue\Api\QueryParameter\Exceptions\QueryParameterRepeated;

readonly class QueryParameterRepeatedDocumentation implements DocumentsProblemType
{
    public function documentedException(): string
    {
        return QueryParameterRepeated::class;
    }

    public function metadataProperties(): array
    {
        return [];
    }

    public function description(): string
    {
        return 'The request sent a parameter more than once where only one of its values could be '
            . 'read, such as `?limit=5&limit=1`. Refused rather than answered about the last value, '
            . 'which is all the server would see. `given.parameter` names it; send it once. A '
            . 'parameter taking several values is spelled with `[]` and repeated per value, which '
            . 'is not a repeat in this sense.';
    }
}
