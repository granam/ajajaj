<?php

declare(strict_types=1);

namespace Ajajaj\Api;

use Ajajaj\Api\Exceptions\ApiFormatNotSupported;
use Symfony\Component\HttpFoundation\Request;

/**
 * Decides whether this API can produce anything the client is willing to accept.
 *
 * A different question from ApiVersionNegotiator's, and asked separately because the answers
 * have different remedies: a version this API does not have is corrected by naming one it
 * does, a media type it cannot serialize by accepting one it can. `Accept: text/csv` names
 * no version at all, and answering it as a version problem would describe the wrong failure.
 *
 * The listener hands it the route's list, built from the `api_platform.formats` container
 * parameter rather than a copy, plus whatever the route declares it also serves.
 *
 * It negotiates over the parsed, q=0-filtered list from AcceptHeader rather than through
 * willdurand/negotiation, which treats `q=0` as the weakest preference instead of the explicit
 * rejection RFC 9110 §12.5.1 defines. That difference is not academic here: a client sending
 * `application/json;q=0, text/csv` — "anything but JSON" — was served JSON with a 200, which is
 * precisely the failure this negotiator exists to prevent.
 *
 * It applies only to routes API Platform does not own. Its resource operations, documentation
 * and error responses each negotiate against a *different* format list, and imposing the
 * resource list on all of them refuses the API's own documentation and its own error type.
 */
readonly class ApiFormatNegotiator
{
    /**
     * @param list<string> $serveable what the route can answer with, its default first
     *
     * @return string|null the served media type the client prefers, or null when it sent no
     *                     `Accept` and gets the default
     *
     * @throws \Ajajaj\Api\Exceptions\ApiFormatNotSupported when nothing this API can produce is acceptable
     */
    public function negotiate(Request $request, array $serveable): ?string
    {
        $accept = $request->headers->get('Accept');

        // No preference is not a failure: RFC 9110 treats an absent Accept as "anything", and
        // the client gets the default representation.
        if ($accept === null || $accept === '') {
            return null;
        }

        $rejected = AcceptHeader::rejectedMediaTypes($request);
        $notRefused = \array_values(\array_filter(
            $serveable,
            static fn(string $served): bool => !isset($rejected[\strtolower($served)])
                && !isset($rejected[\strtolower(\explode('/', $served, 2)[0]) . '/*']),
        ));

        // Everything the client listed it may also have excluded with q=0, leaving nothing to
        // offer, which is a refusal rather than an absence of preference.
        foreach (AcceptHeader::acceptableMediaTypes($request) as $mediaType) {
            // acceptableMediaTypes() already left out what was refused, so only a wildcard, which
            // can match a refused type, needs the narrower list.
            $produced = $this->producedFor($mediaType, \str_contains($mediaType, '*') ? $notRefused : $serveable);

            if ($produced !== null) {
                return $produced;
            }
        }

        throw new ApiFormatNotSupported($accept, $serveable);
    }

    /**
     * The served type answering one the client accepts. A wildcard the client has not excluded
     * means anything we serve will do, and gets the first of them, the default.
     *
     * Matched here rather than by asking willdurand/negotiation a second time on a bare `*\/*`,
     * which is how API Platform works around the same library quirk: that retry looks only at
     * whether the raw header contains the substring, so it also fires for `*\/*;q=0` — a client
     * saying "anything except everything" — and for a `*\/*` appearing inside a parameter
     * value. Working from the parsed, q=0-filtered list makes both cases fall out.
     *
     * @param list<string> $serveable
     */
    private function producedFor(string $mediaType, array $serveable): ?string
    {
        if ($mediaType === '*/*') {
            return $serveable[0] ?? null;
        }

        [$type] = \explode('/', $mediaType, 2);

        foreach ($serveable as $supported) {
            if (\strcasecmp($mediaType, $supported) === 0) {
                return $supported;
            }

            // `application/*` accepts every media type of that top-level type.
            if (\str_ends_with($mediaType, '/*') && \str_starts_with($supported, $type . '/')) {
                return $supported;
            }
        }

        return null;
    }
}
