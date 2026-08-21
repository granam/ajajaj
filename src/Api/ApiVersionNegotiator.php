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
 *
 * **Every listed media range is considered, not the first one that matches.** Accept is a
 * list, and RFC 9110 §12.5.1 makes it a list of *alternatives* — a client offering
 * `vnd.ajajaj.v9+json;q=0.9, vnd.ajajaj.v1+json;q=1.0` is saying it would prefer v9 but will
 * take v1, and refusing that is refusing a request we can serve. Matching the header as one
 * string did exactly that, and decided the outcome by the order the client happened to write
 * its alternatives in: the same two types listed the other way round succeeded. That went
 * unnoticed while this had a single caller; it must not now that every route negotiates.
 *
 * A range with `q=0` is an explicit rejection, not a preference, so a version named only to be
 * excluded is neither honoured nor reported as unsupported.
 */
final class ApiVersionNegotiator
{
    private const string VENDOR_TYPE_PATTERN = '#^application/vnd\.' . ApiVersion::VENDOR . '\.v(?<version>[^+\s;]+)\+json$#i';

    public function negotiate(Request $request): ApiVersion
    {
        $unsupported = null;

        foreach (AcceptHeader::acceptableMediaTypes($request) as $mediaType) {
            if (\preg_match(self::VENDOR_TYPE_PATTERN, $mediaType, $matches) !== 1) {
                // Not one of ours — `application/json`, a wildcard, or a type this API cannot
                // produce at all. Either way it expresses no version preference, and a client
                // willing to take it is a client we can answer with the default. That is what
                // makes a list containing both v9 and application/json a request we serve
                // rather than refuse: the client offered an alternative that has no opinion.
                return ApiVersion::default();
            }

            $version = ApiVersion::tryFrom($matches['version']);

            if ($version !== null) {
                return $version;
            }

            // Keep the *first* unsupported version, which is the one the client most preferred
            // and therefore the one it can act on correcting.
            $unsupported ??= $matches['version'];
        }

        if ($unsupported !== null) {
            throw new UnsupportedApiVersion($unsupported, ApiVersion::cases());
        }

        return ApiVersion::default();
    }

}
