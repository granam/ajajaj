<?php

declare(strict_types=1);

namespace Ajajaj\Api;

use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Settles what this API will produce for a request, on every route, before anything else can
 * answer.
 *
 * What a client accepts is a property of the request, not of the endpoint that happens to
 * serve it, so a request we cannot satisfy must be refused identically wherever it lands. It
 * was not, in both directions. `ApiVersionNegotiator` had one consumer — the entrypoint
 * controller — while the catalogue routes are API Platform operations whose own content
 * negotiation runs first and throws a bare NotAcceptableHttpException; so an unknown version
 * published `unsupported-api-version` on `/` and `not-acceptable` with empty `metadata` on
 * `/products`. Both were 406, which is why a client branching on `status` saw nothing wrong —
 * but this API tells clients to branch on `type`, and there they disagreed, with the
 * supported media types reaching the client only through `detail`, prose RFC 9457 says a
 * client must not parse. Conversely the entrypoint negotiated no format at all and answered
 * `Accept: text/csv` with 200 and a JSON body.
 *
 * Negotiating here rather than translating the framework's exception afterwards is what makes
 * the answer uniform for routes that do not exist yet: an endpoint added tomorrow inherits it
 * without its author knowing this class exists. Translation would also have to infer, from a
 * message, whether a given 406 was about a version or a format.
 *
 * **Version before format**, which is the ordering that carries meaning. A client naming
 * `application/vnd.ajajaj.v9+json` has named a media type this API cannot serve, so format
 * negotiation alone would refuse it as an unsupported *format* — true, but useless: the
 * remedy is to name a version that exists, and `expected.supported` would list media types
 * without saying that the version is what was wrong. Asking the narrower question first is
 * what lets each failure describe itself.
 *
 * It runs at RequestEvent's default priority, which is below RouterListener and far above any
 * state provider, so both questions are settled before API Platform reads the Accept header.
 * A request to an unknown path is refused by the router first, which is correct: a 404 does
 * not become a 406 because the client also asked for something we could not have served.
 */
final readonly class ContentNegotiationListener
{
    public function __construct(
        private ApiVersionNegotiator $versionNegotiator,
        private ApiFormatNegotiator $formatNegotiator,
    ) {}

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        // Throws UnsupportedApiVersion / UnsupportedApiFormat, each of which describes itself
        // as a problem and carries the 406. Nothing is done with the resolved version here:
        // this listener exists for the refusal, and a consumer that needs the version
        // negotiates it again from the same header for the same answer.
        $this->versionNegotiator->negotiate($event->getRequest());
        $this->formatNegotiator->negotiate($event->getRequest());
    }
}
