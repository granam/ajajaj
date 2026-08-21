<?php

declare(strict_types=1);

namespace Ajajaj\Api;

use Negotiation\Negotiator;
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
 */
final readonly class ApiFormatNegotiator
{
    /** @var list<string> */
    private array $supportedMediaTypes;

    /**
     * @param array<string, list<string>> $formats the api_platform.formats parameter — format
     *                                             key to the media types that select it
     */
    public function __construct(
        private Negotiator $negotiator,
        array $formats,
    ) {
        $this->supportedMediaTypes = \array_merge(...\array_values($formats));
    }

    /**
     * @throws UnsupportedApiFormat when nothing this API can produce is acceptable
     */
    public function negotiate(Request $request): void
    {
        $accept = $request->headers->get('Accept');

        // No preference is not a failure: RFC 9110 treats an absent Accept as "anything", and
        // the client gets the default representation.
        if ($accept === null || $accept === '') {
            return;
        }

        if ($this->negotiator->getBest($accept, $this->supportedMediaTypes) !== null) {
            return;
        }

        // willdurand/negotiation reads media-range parameters as match constraints, so a
        // wildcard carrying informational ones — `*/*; charset=utf-8`, which PhpStorm sends —
        // fails to match anything. API Platform retries on a bare wildcard for the same
        // reason; without this the tooling most likely to explore the API is the tooling most
        // likely to be refused. (api-platform/core#1532)
        if (\str_contains($accept, '*/*') && $this->negotiator->getBest('*/*', $this->supportedMediaTypes) !== null) {
            return;
        }

        throw new UnsupportedApiFormat($accept, $this->supportedMediaTypes);
    }
}
