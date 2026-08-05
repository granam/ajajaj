<?php

declare(strict_types=1);

namespace Ajajaj\Api;

use Symfony\Component\HttpFoundation\Request;

/**
 * Resolves which API version a request is asking for from its Accept header.
 *
 * Accepted forms:
 *   application/vnd.ajajaj.v1+json   an explicit version
 *   application/json                 no opinion — gets the default
 *   *\/*                             no opinion — gets the default
 *   (absent)                         no opinion — gets the default
 *
 * A recognised vendor type naming a version we do not implement is an error rather
 * than a silent downgrade: a client that explicitly asked for v3 must not be handed
 * v1 output and left to misread it as v3.
 */
final class ApiVersionNegotiator
{
    private const string VENDOR_TYPE_PATTERN = '#application/vnd\.' . ApiVersion::VENDOR . '\.v(?<version>[^+\s;]+)\+json#i';

    public function negotiate(Request $request): ApiVersion
    {
        $requestedVersion = $this->extractRequestedVersion($request);

        if ($requestedVersion === null) {
            return ApiVersion::default();
        }

        return ApiVersion::tryFrom($requestedVersion)
            ?? throw new UnsupportedApiVersion($requestedVersion, ApiVersion::cases());
    }

    private function extractRequestedVersion(Request $request): ?string
    {
        $acceptHeader = $request->headers->get('Accept');

        if ($acceptHeader === null) {
            return null;
        }

        if (\preg_match(self::VENDOR_TYPE_PATTERN, $acceptHeader, $matches) !== 1) {
            return null;
        }

        return $matches['version'];
    }
}
