<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

use Ajajaj\Api\Idempotency\Exceptions\IdempotencyKeyReused;

readonly class IdempotencyKeyReusedDocumentation implements DocumentsProblemType
{
    public function documentedException(): string
    {
        return IdempotencyKeyReused::class;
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
