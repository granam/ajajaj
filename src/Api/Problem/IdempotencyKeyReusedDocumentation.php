<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

final readonly class IdempotencyKeyReusedDocumentation implements DocumentsProblemType
{
    public function typeSlug(): string
    {
        return 'idempotency-key-reused';
    }

    public function metadataProperties(): array
    {
        return [];
    }

    public function description(): string
    {
        return 'The Idempotency-Key was already used for a different request. Retrying this '
            . 'request unchanged will not help; send it with a key not used before.';
    }
}
