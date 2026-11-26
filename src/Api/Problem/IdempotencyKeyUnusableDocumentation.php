<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

use Ajajaj\Api\Idempotency\Exceptions\IdempotencyKeyUnusable;

readonly class IdempotencyKeyUnusableDocumentation implements DocumentsProblemType
{
    public function documentedException(): string
    {
        return IdempotencyKeyUnusable::class;
    }

    public function metadataProperties(): array
    {
        // `expected.maxLength` is core vocabulary in the same family as `minimum` and
        // `maximum`, so it needs no member of its own here.
        return [];
    }

    public function description(): string
    {
        return 'The Idempotency-Key header was longer than the published maximum, or carried '
            . 'characters other than printable ASCII. It is refused rather than shortened, '
            . 'because shortening it could merge two keys meant to stay apart.';
    }
}
