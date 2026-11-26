<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

use Ajajaj\Exceptions\RequestFieldInvalid;

/**
 * What a `request-field-invalid` body carries beyond the standard members.
 *
 * Core rather than a module's, for the same reason as the version and format types: a field
 * of a request body failing a rule is the API's own concern and addresses itself in RFC
 * 6901's vocabulary, not any domain's. It names no domain concept, so ProblemSchema stays
 * free of one.
 *
 * Its metadata is entirely core vocabulary — `given.pointer` and `given.value` — so nothing
 * is added here. Declared anyway so the type appears in the published components with its
 * description, since a client can receive it from every write endpoint.
 */
readonly class RequestFieldInvalidDocumentation implements DocumentsProblemType
{
    public function documentedException(): string
    {
        return RequestFieldInvalid::class;
    }

    public function metadataProperties(): array
    {
        return [];
    }

    public function description(): string
    {
        return 'A field of the request body broke a rule. `given.pointer` is an RFC 6901 JSON '
            . 'Pointer to the offending member — `/code`, `/translations/cs/slug` — and the '
            . 'empty pointer addresses the body as a whole, which is what a rule spanning '
            . 'several fields reports. A request failing in more than one field publishes one '
            . 'of these per field inside `errors`, so a client can correct everything in a '
            . 'single round trip rather than one field per attempt. The status is 422: the '
            . 'body was valid JSON and was understood, and only its content failed. A body '
            . 'that is not JSON, or one sent under a media type the endpoint does not accept, '
            . 'is a 400 instead.';
    }
}
