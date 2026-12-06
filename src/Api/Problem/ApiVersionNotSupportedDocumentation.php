<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

use Ajajaj\Api\Exceptions\ApiVersionNotSupported;

/**
 * What an `api-version-not-supported` body carries beyond the standard members.
 *
 * One of the problem types core itself raises, and an exception to the rule that a module
 * documents its own: versioning is not a module's concern but the API's, and `Accept` is
 * HTTP's word rather than any domain's — so documenting it here names no domain concept and
 * keeps ProblemSchema free of one, which is the property that rule protects.
 *
 * Its metadata is entirely core vocabulary — `given.header` and `expected.allowed` — so
 * nothing is added here. It is declared anyway so the type appears in the published
 * components with its description: a client reading the documentation should be able to find
 * every error it can receive, and this one it can receive from every route.
 */
readonly class ApiVersionNotSupportedDocumentation implements DocumentsProblemType
{
    public function documentedException(): string
    {
        return ApiVersionNotSupported::class;
    }

    public function metadataProperties(): array
    {
        return [];
    }

    public function description(): string
    {
        return 'The Accept header named a version of this API that does not exist. '
            . '`expected.allowed` lists the versions this endpoint can produce, so a client can '
            . 'correct itself without reading the documentation. A version is never silently '
            . 'downgraded: a client that explicitly asked for v3 must not be handed v1 output '
            . 'and left to misread it as v3. Asking for no version — `application/json`, '
            . '`*/*`, or no header at all — is not this error and is served the default '
            . 'version.';
    }
}
