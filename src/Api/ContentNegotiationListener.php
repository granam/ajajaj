<?php

declare(strict_types=1);

namespace Ajajaj\Api;

use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Settles what this API will produce for a request, on every route of the versioned surface,
 * before anything else can answer.
 *
 * What a client accepts is a property of the request, not of the endpoint that happens to serve
 * it, so a request we cannot satisfy must be refused identically wherever it lands. It was not.
 * `ApiVersionNegotiator` had exactly one consumer — the entrypoint controller — while the
 * catalogue routes are API Platform operations whose own content negotiation runs first and
 * throws a bare NotAcceptableHttpException; so an unknown version published
 * `unsupported-api-version` on `/` and `not-acceptable` with empty `metadata` on `/products`.
 * Both were 406, which is why the divergence was invisible to a client branching on `status` —
 * but this API tells clients to branch on `type`, and there the same request got two unrelated
 * answers, with the supported media types reaching the client only through `detail`, prose
 * RFC 9457 forbids parsing.
 *
 * Negotiating in a listener rather than translating the framework's exception afterwards is
 * what makes the answer uniform for routes that do not exist yet: an endpoint added tomorrow
 * inherits it without its author knowing this class exists. Translation would also have to
 * infer, from a message, whether a given 406 was about a version or a format.
 *
 * **Version is asked before format, and the order carries meaning.** A client naming
 * `application/vnd.ajajaj.v9+json` has also named a media type this API cannot serve, so format
 * negotiation alone would refuse it as an unsupported *format* — true and useless, since the
 * remedy is to name a version that exists and a list of media types does not say so.
 *
 * **Format is negotiated only where nothing else does.** API Platform already negotiates its
 * own routes, against the format list each of them actually serves — `formats` for a resource,
 * `docs_formats` for the documentation, `error_formats` for an error. Those lists differ, and a
 * listener applying the resource list to all of them refuses `text/html` on `/docs` and
 * `application/problem+json` on `/products`: the API rejecting its own documentation and its
 * own error type. So format is settled here for our own controllers only, and left to API
 * Platform where API Platform owns it.
 *
 * Version is different, and *is* asked everywhere: no framework negotiates it, and answering it
 * uniformly is the entire point.
 *
 * It runs at RequestEvent's default priority, below RouterListener and far above any state
 * provider, so the decision is made after the route is known and before API Platform reads the
 * Accept header. A request to an unknown path is refused by the router first, which is correct:
 * a 404 does not become a 406 because the client also asked for something we could not serve.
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

        $request = $event->getRequest();

        // A route that declares itself outside the versioned surface — /health, whose consumers
        // are probes that cannot negotiate and must not start failing because the API gained a
        // version. Declared on the route rather than listed here, so the claim sits next to the
        // code making it and a rename cannot silently revoke it.
        if ($request->attributes->getBoolean(UnversionedRoute::DEFAULT)) {
            return;
        }

        // Throws UnsupportedApiVersion, which describes itself as a problem and carries the 406.
        $this->versionNegotiator->negotiate($request);

        // API Platform negotiates its own routes against their own format lists, which differ
        // per route family; second-guessing it here refuses the documentation and the error
        // format. Both markers are needed: a resource operation carries `_api_resource_class`,
        // while the documentation route carries only `_api_respond`.
        if (
            $request->attributes->has('_api_resource_class')
            || $request->attributes->has('_api_respond')
        ) {
            return;
        }

        $this->formatNegotiator->negotiate($request);
    }
}
