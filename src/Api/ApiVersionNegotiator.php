<?php

declare(strict_types=1);

namespace Ajajaj\Api;

use Ajajaj\Api\Exceptions\ApiVersionNotAvailable;
use Ajajaj\Api\Exceptions\ApiVersionNotSupported;
use Symfony\Component\HttpFoundation\Request;

/**
 * Resolves which API version a request is asking for from its Accept header.
 *
 * Accepted forms:
 *   application/vnd.ajajaj.v1+json   an explicit version
 *   application/json                 no opinion — gets the default
 *   *\/*                             no opinion, and no consent — see below
 *   (absent)                         no opinion — gets the default
 *
 * A recognised vendor type naming a version we do not implement is an error rather
 * than a silent downgrade: a client that explicitly asked for v3 must not be handed
 * v1 output and left to misread it as v3.
 *
 * **Only a type this route can actually serve waives that**, and a wildcard never does. The
 * three cases are different acts, though the header spells them alike. `application/json` is a
 * media type the client typed and we serve, so listing it beside v9 offers an alternative we
 * can meet — "v9 if you have it, otherwise whatever this is". `*\/*` is boilerplate the HTTP
 * library appended, which curl, Postman, Guzzle, requests and every browser do unless told
 * otherwise, so reading it as consent to any version reads consent from a default nobody chose.
 * And `text/html` on a JSON route is neither: a type we cannot answer with cannot be the
 * alternative that makes the request serveable.
 *
 * Waiving on all three turned the promise above into "unless you also sent a wildcard", which
 * is very nearly every real client: `application/vnd.ajajaj.v9+json, *\/*` answered 200 with v1
 * output, and so did `v9+json, text/html;q=0.9, *\/*;q=0.8` — the header a browser sends. So the
 * guarantee held for a hand-written header and lapsed for the real ones.
 *
 * A wildcard alone still gets the default, and so does a header naming no version at all. A
 * wildcard only stops *suppressing* an unsupported version named in the same header.
 *
 * **A version core knows is still refused where the endpoint cannot produce it**, under its own
 * type (`ApiVersionNotAvailable`), because "that version does not exist" and "not here" ask the
 * client for different corrections. It counts as named, like an unknown one, so a later
 * alternative still decides.
 *
 * **Which types count as serveable is the caller's to supply, because it is per route.** A
 * resource negotiates against `formats`, the documentation against `docs_formats`, an error
 * against `error_formats`; this negotiator runs on every route, so holding any one of those
 * lists itself would impose it on all of them. That is the coupling ContentNegotiationListener
 * and UnsupportedFormatExceptionListener both exist to avoid, and it is not hypothetical — an
 * earlier draft holding `formats` refused `/openapi` for `v9+json, application/vnd.openapi+json`
 * and `/errors/{status}` for `v9+json, application/problem+json`, both types those routes serve.
 *
 * `null` means the caller does not know the list because something else owns it — API Platform,
 * for its own routes. Then any concrete type is taken as an alternative offered, and whatever
 * does own the list refuses it a moment later if the route cannot serve it. Only the wildcard
 * rule is applied, which is the part that is the same everywhere and the part this class is for.
 */
class ApiVersionNegotiator
{
    private const string VENDOR_TYPE_PATTERN = '#^application/vnd\.' . ApiVersion::VENDOR . '\.v(?<version>[^+\s;]+)\+json$#i';

    /**
     * @param list<string>|null $serveableMediaTypes what this route can answer with, or null
     *                                               when another layer owns that list and will
     *                                               refuse an unserveable type itself
     * @param list<ApiVersion> $producibleVersions what the code behind this route can produce;
     *                                             always holds the default
     *
     * @throws ApiVersionNotSupported when the most preferred version named is one core does not know
     * @throws ApiVersionNotAvailable when it is one core knows but this route cannot produce
     * @throws \LogicException when the default is served to a route whose list lacks it
     */
    public function negotiate(Request $request, ?array $serveableMediaTypes, array $producibleVersions): ApiVersion
    {
        $refused = null;

        foreach (AcceptHeader::acceptableMediaTypes($request) as $mediaType) {
            if (\preg_match(self::VENDOR_TYPE_PATTERN, $mediaType, $matches) !== 1) {
                if (self::waives($mediaType, $serveableMediaTypes)) {
                    return self::defaultWithin($producibleVersions);
                }

                // A wildcard, or a type this route cannot answer with. Neither says which
                // version the client wants, and neither is an alternative it offered, so keep
                // reading: a version named later still decides, which is what makes the outcome
                // independent of the order the client wrote them in.
                continue;
            }

            $version = ApiVersion::tryFrom($matches['version']);

            if ($version !== null && \in_array($version, $producibleVersions, true)) {
                return $version;
            }

            // Keep the *first* refused version, which is the one the client most preferred
            // and therefore the one it can act on correcting.
            $refused ??= $version === null
                ? new ApiVersionNotSupported($matches['version'], $producibleVersions)
                : new ApiVersionNotAvailable($version, $producibleVersions);
        }

        if ($refused !== null) {
            throw $refused;
        }

        return self::defaultWithin($producibleVersions);
    }

    /**
     * Enforces here what `ApiVersionSupport` promises, since a replacement of that seam may not.
     *
     * @param list<ApiVersion> $producibleVersions
     */
    private static function defaultWithin(array $producibleVersions): ApiVersion
    {
        if (!\in_array(ApiVersion::default(), $producibleVersions, true)) {
            throw new \LogicException(\sprintf(
                'The route cannot produce the default API version v%s, so a client naming no version '
                . 'could not be answered. Every list ApiVersionSupport answers must include it.',
                ApiVersion::default()->value,
            ));
        }

        return ApiVersion::default();
    }

    /**
     * Whether naming this type says the client will take whatever version we serve.
     *
     * A concrete media type this route can answer with does. A wildcard is deliberately not
     * matched — `*\/*` and `application/*` do cover our types, which is exactly why matching
     * them would read consent from a header the client's library wrote.
     *
     * Close to ApiFormatNegotiator::producedFor() and deliberately not shared with it: that one
     * answers which served type the request would get, so a wildcard is a match there and the
     * opposite of one here. What the two have in common is a case-insensitive comparison; what
     * they disagree on is the whole point of this class.
     *
     * @param list<string>|null $serveableMediaTypes
     */
    private static function waives(string $mediaType, ?array $serveableMediaTypes): bool
    {
        if (\str_ends_with($mediaType, '/*')) {
            return false;
        }

        // Nobody here knows what this route serves, so a concrete type is taken at face value
        // as an alternative the client offered; the layer that owns the list refuses it later.
        if ($serveableMediaTypes === null) {
            return true;
        }

        return \array_any(
            $serveableMediaTypes,
            static fn(string $serveable): bool => \strcasecmp($mediaType, $serveable) === 0,
        );
    }
}
