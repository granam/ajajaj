<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

/**
 * What an `unsupported-api-format` body carries beyond the standard members.
 *
 * Documented in core alongside `unsupported-api-version` for the same reason: which media
 * types this API can produce is the API's own concern, and `Accept` is HTTP's word rather
 * than any domain's, so naming it here introduces no module's vocabulary into core.
 *
 * Its metadata is entirely core vocabulary — `given.header` and `expected.supported` — so
 * nothing is added. The declaration exists so the type is published with its description,
 * and above all so the *distinction* from `unsupported-api-version` is documented: both are
 * 406s about the Accept header, and a client needs to know which one tells it to change the
 * version and which to change the media type.
 */
final readonly class UnsupportedApiFormatDocumentation implements DocumentsProblemType
{
    public function typeSlug(): string
    {
        return 'unsupported-api-format';
    }

    public function metadataProperties(): array
    {
        return [];
    }

    public function description(): string
    {
        return 'The Accept header asked for a representation this API cannot produce at all. '
            . 'Distinct from `unsupported-api-version`, which means the media type was one of '
            . 'ours but named a version that does not exist: the remedy there is to name a '
            . 'version that does, and here to accept a media type listed in '
            . '`expected.supported`. Asking for nothing in particular — no header, or `*/*` — '
            . 'is not this error and is served the default representation.';
    }
}
