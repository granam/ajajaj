<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

final readonly class IdempotencyStoreUnavailableDocumentation implements DocumentsProblemType
{
    public function typeSlug(): string
    {
        return 'idempotency-store-unavailable';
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
