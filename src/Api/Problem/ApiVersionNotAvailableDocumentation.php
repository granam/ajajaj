<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

use Ajajaj\Api\Exceptions\ApiVersionNotAvailable;

/**
 * What an `api-version-not-available` body carries beyond the standard members: nothing, its
 * metadata is core vocabulary. Documented here for the reason ApiVersionNotSupportedDocumentation
 * gives: versioning is the API's concern, not a module's.
 */
readonly class ApiVersionNotAvailableDocumentation implements DocumentsProblemType
{
    public function documentedException(): string
    {
        return ApiVersionNotAvailable::class;
    }

    public function metadataProperties(): array
    {
        return [];
    }

    public function description(): string
    {
        return 'The Accept header named a version of this API that exists, but which the code '
            . 'behind this endpoint cannot produce. `expected.allowed` lists the versions it can. '
            . 'Unlike `api-version-not-supported`, the version may still be served by other '
            . 'endpoints; `supportedVersions` at `/` lists the ones every endpoint produces. '
            . 'A version is never silently downgraded.';
    }
}
