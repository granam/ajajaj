<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

use Ajajaj\Api\Exceptions\ApiFormatNotSupported;

/**
 * What an `api-format-not-supported` body carries beyond the standard members.
 *
 * Documented in core alongside `api-version-not-supported` for the same reason: which media
 * types this API can produce is the API's own concern, and `Accept` is HTTP's word rather
 * than any domain's, so naming it here introduces no module's vocabulary into core.
 *
 * Its metadata is entirely core vocabulary — `given.header` and `expected.allowed` — so
 * nothing is added. The declaration exists so the type is published with its description,
 * and above all so the *distinction* from `api-version-not-supported` is documented: both are
 * 406s about the Accept header, and a client needs to know which one tells it to change the
 * version and which to change the media type.
 */
readonly class ApiFormatNotSupportedDocumentation implements DocumentsProblemType
{
    public function documentedException(): string
    {
        return ApiFormatNotSupported::class;
    }

    public function metadataProperties(): array
    {
        return [];
    }

    public function description(): string
    {
        return 'The Accept header asked for a representation this API cannot produce at all. '
            . 'Distinct from `api-version-not-supported`, which means the media type was one of '
            . 'ours but named a version that does not exist: the remedy there is to name a '
            . 'version that does, and here to accept a media type listed in '
            . '`expected.allowed`. Asking for nothing in particular — no header, or `*/*` — '
            . 'is not this error and is served the default representation.';
    }
}
