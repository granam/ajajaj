<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

use Ajajaj\Api\Idempotency\Exceptions\IdempotencyStoreUnavailable;

readonly class IdempotencyStoreUnavailableDocumentation implements DocumentsProblemType
{
    public function documentedException(): string
    {
        return IdempotencyStoreUnavailable::class;
    }

    public function metadataProperties(): array
    {
        return [];
    }

    public function description(): string
    {
        return 'The store that remembers idempotency keys could not be reached, so this request '
            . 'could not be told apart from a retry of itself and was not carried out. Nothing '
            . 'was created. Retry after the interval in Retry-After.';
    }
}
