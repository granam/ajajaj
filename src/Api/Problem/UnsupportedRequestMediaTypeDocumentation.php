<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

/**
 * What an `unsupported-request-media-type` body carries beyond the standard members.
 *
 * Core rather than a module's, like the other representation problems: which media types a
 * body may arrive as is HTTP's question and names no domain concept.
 */
final readonly class UnsupportedRequestMediaTypeDocumentation implements DocumentsProblemType
{
    public function typeSlug(): string
    {
        return 'unsupported-request-media-type';
    }

    public function metadataProperties(): array
    {
        return [];
    }

    public function description(): string
    {
        return 'The request body arrived under a Content-Type this operation does not accept. '
            . '`expected.supported` lists the ones it does, so a client can correct itself '
            . 'without reading the documentation. This matters most on PATCH, where the media '
            . 'type is the contract: `application/merge-patch+json` is what says an omitted '
            . 'member is preserved rather than cleared, and accepting a patch sent as plain '
            . 'JSON would let a client apply the opposite rule believing it had applied this '
            . 'one. A charset or other parameter on the header is ignored when matching.';
    }
}
