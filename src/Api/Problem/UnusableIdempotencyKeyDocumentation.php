<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

final readonly class UnusableIdempotencyKeyDocumentation implements DocumentsProblemType
{
    public function typeSlug(): string
    {
        return 'unusable-idempotency-key';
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
