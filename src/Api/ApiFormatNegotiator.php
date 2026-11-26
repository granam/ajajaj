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
 * The supported list comes from the `api_platform.formats` container parameter rather than a
 * copy: config/packages/api_platform.yaml is where the media types are decided, and a second
 * list here would silently disagree with it the first time one was edited — publishing a set
 * of types the API does not actually serve.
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
    /** @var list<string> */
    private array $supportedMediaTypes;

    /**
     * @param array<string, list<string>> $formats the api_platform.formats parameter — format
     *                                             key to the media types that select it
     */
    public function __construct(
        array $formats,
    ) {
        $this->supportedMediaTypes = \array_merge(...\array_values($formats));
    }

    /**
     * @throws \Ajajaj\Api\Exceptions\ApiFormatNotSupported when nothing this API can produce is acceptable
     */
    public function negotiate(Request $request): void
    {
        $accept = $request->headers->get('Accept');

        // No preference is not a failure: RFC 9110 treats an absent Accept as "anything", and
        // the client gets the default representation.
        if ($accept === null || $accept === '') {
            return;
        }

        $acceptable = AcceptHeader::acceptableMediaTypes($request);

        // Everything the client listed, it also excluded with q=0. There is nothing left to
        // offer, which is a refusal rather than an absence of preference.
        if ($acceptable === []) {
            throw new ApiFormatNotSupported($accept, $this->supportedMediaTypes);
        }

        foreach ($acceptable as $mediaType) {
            if ($this->canProduce($mediaType)) {
                return;
            }
        }

        throw new ApiFormatNotSupported($accept, $this->supportedMediaTypes);
    }

    /**
     * A wildcard the client has not excluded means anything we serve will do.
     *
     * Matched here rather than by asking willdurand/negotiation a second time on a bare `*\/*`,
     * which is how API Platform works around the same library quirk: that retry looks only at
     * whether the raw header contains the substring, so it also fires for `*\/*;q=0` — a client
     * saying "anything except everything" — and for a `*\/*` appearing inside a parameter
     * value. Working from the parsed, q=0-filtered list makes both cases fall out.
     */
    private function canProduce(string $mediaType): bool
    {
        if ($mediaType === '*/*') {
            return true;
        }

        [$type] = \explode('/', $mediaType, 2);

        foreach ($this->supportedMediaTypes as $supported) {
            if (\strcasecmp($mediaType, $supported) === 0) {
                return true;
            }

            // `application/*` accepts every media type of that top-level type.
            if (\str_ends_with($mediaType, '/*') && \str_starts_with($supported, $type . '/')) {
                return true;
            }
        }

        return false;
    }
}
