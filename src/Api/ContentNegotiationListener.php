<?php

declare(strict_types=1);

namespace Ajajaj\Api;

use Ajajaj\Worker\SafeToKeepBetweenRequests;
use ApiPlatform\Metadata\Exception\OperationNotFoundException;
use ApiPlatform\Metadata\Exception\ResourceClassNotFoundException;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Serializer\Encoder\EncoderInterface;

/**
 * Settles what this API will produce for a request, on every route of the versioned surface,
 * before anything else can answer.
 *
 * What a client accepts is a property of the request, not of the endpoint that happens to serve
 * it, so a request we cannot satisfy must be refused identically wherever it lands. It was not.
 * `ApiVersionNegotiator` had exactly one consumer — the entrypoint controller — while the
 * catalogue routes are API Platform operations whose own content negotiation runs first and
 * throws a bare NotAcceptableHttpException; so an unknown version published
 * `api-version-not-supported` on `/` and `not-acceptable` with empty `metadata` on `/products`.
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
 *
 * Not `readonly`, unlike its sibling negotiators: the resource-class lookup below is memoised,
 * which is a write after construction. Safe under worker mode because what it caches is a
 * property of a class rather than of a request — the same class always gets the same answer, so
 * nothing of one request's can reach the next.
 */
#[SafeToKeepBetweenRequests(because: 'the memoised lookup is keyed by resource class and answers from '
    . 'compiled API Platform metadata, so the same class always yields the same list — nothing '
    . 'of one request can reach the next')]
class ContentNegotiationListener
{
    /** Request attribute carrying the version this listener negotiated. */
    public const string NEGOTIATED_VERSION = '_ajajaj_api_version';

    /** @var list<string> */
    private readonly array $resourceMediaTypes;

    /** @var array<string, list<string>|null> */
    private array $outputFormats = [];

    /**
     * @param array<string, list<string>> $formats the api_platform.formats parameter
     */
    public function __construct(
        private readonly ApiVersionNegotiator $versionNegotiator,
        private readonly ApiFormatNegotiator $formatNegotiator,
        private readonly ResourceMetadataCollectionFactoryInterface $resourceMetadataFactory,
        private readonly EncoderInterface $encoder,
        array $formats,
    ) {
        $this->resourceMediaTypes = \array_merge(...\array_values($formats));
    }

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

        // API Platform negotiates its own routes against their own format lists, which differ
        // per route family; second-guessing it here refuses the documentation and the error
        // format. Both markers are needed: a resource operation carries `_api_resource_class`,
        // while the documentation and the not-exposed IRI stub carry only `_api_respond`.
        $isApiPlatformRoute = $request->attributes->has('_api_resource_class')
            || $request->attributes->has('_api_respond');

        // Whether a concrete type the client named is an alternative this route could answer
        // with is a *format* question, so it has to be asked against the list that governs the
        // route — and those lists differ per route family.
        //
        // The same flag decides both halves, deliberately. Deciding them on different signals
        // let one route fall between: `/validation_errors/{id}` carries neither marker, so the
        // format negotiator below claimed it while the waiver was left open — and the same
        // header then answered `api-version-not-supported` on `/` and `api-format-not-supported`
        // there, which is the divergence this listener exists to remove.
        $version = $this->versionNegotiator->negotiate(
            $request,
            $isApiPlatformRoute ? $this->serveableMediaTypes($request) : $this->resourceMediaTypes,
        );

        // Kept for the entrypoint controller, which publishes the negotiated version in its
        // body. Re-negotiating there would ask the same question twice and, now that the answer
        // depends on the route's format list, would have to rediscover which list applied.
        $request->attributes->set(self::NEGOTIATED_VERSION, $version);

        if ($isApiPlatformRoute) {
            return;
        }

        $this->formatNegotiator->negotiate($request);
    }

    /**
     * The media types this route can answer with, or null when nothing here can know them.
     *
     * **Read from the matched operation, never inferred.** Four drafts inferred it instead —
     * from a global parameter, from which `_api_*` attributes a route carried, from whether API
     * Platform would refuse the type itself, from `error_formats` — and each refused a request
     * some route could serve, because the families do not partition the way any of those
     * signals suggest. The `Error` resource is the sharpest example: its operations declare
     * `text/html`, `application/xml` and `text/xml`, none of which appear in
     * `%api_platform.error_formats%`, so judging it by that parameter refuses three types it
     * renders.
     *
     * An operation's `outputFormats` is the list API Platform will itself negotiate against, so
     * asking it is not a second opinion — it is the same one, before the fact.
     *
     * Null is for the documentation alone — the one route reaching here that negotiates its own
     * format *and* refuses what it cannot serve. Everything else is answered against the
     * resource list, our own controllers by construction and the not-exposed IRI stub because
     * it refuses nothing itself.
     *
     * @return list<string>|null
     */
    private function serveableMediaTypes(Request $request): ?array
    {
        $resourceClass = $request->attributes->get('_api_resource_class');
        $operationName = $request->attributes->get('_api_operation_name');

        if (!\is_string($resourceClass) || !\is_string($operationName)) {
            // An API Platform route with no operation to ask. Only the documentation is left
            // open: it negotiates against its own `docs_formats` and does refuse what it cannot
            // serve, so a list of ours would be the wrong one to impose.
            //
            // The not-exposed IRI stub is not that. `NotExposedAction` throws unconditionally
            // and negotiates nothing, so leaving its question open meant nothing ever asked it:
            // `image/png` — a type this API cannot serve anywhere — waived an explicitly named
            // unsupported version. Same shape as the error routes, which never refuse either.
            // Nothing is deferred to unless something downstream actually refuses.
            return $this->negotiatesItsOwnFormat($request) ? null : $this->resourceMediaTypes;
        }

        $outputFormats = $this->outputFormatsOf($resourceClass, $operationName);

        return $outputFormats ?? $this->resourceMediaTypes;
    }

    /**
     * Whether a body can be produced in this format at all.
     *
     * `html` is the documented exception: no serializer encoder handles it, but an error route
     * renders it through Symfony's error renderer, so refusing it would refuse a request
     * `/errors/{status}` answers.
     */
    private function canEncode(string $format): bool
    {
        return $format === 'html' || $this->encoder->supportsEncoding($format);
    }

    /**
     * Whether this route settles its own format, and refuses what it cannot serve.
     *
     * Only API Platform's documentation does, among the routes that reach here — hence matching
     * its controller rather than a route name, which a rename would silently revoke. A route
     * that merely *has* its own format list is not enough: what makes deferring safe is that
     * something downstream actually says no.
     */
    private function negotiatesItsOwnFormat(Request $request): bool
    {
        return $request->attributes->get('_controller') === 'api_platform.action.documentation';
    }

    /**
     * The operation's declared output formats that this deployment can serialize, or null if
     * there are none — in which case the caller falls back to the configured `formats`.
     *
     * Note that is *our* fallback, not a restatement of API Platform's: it falls back to
     * `errorFormats` for an error operation and `formats` otherwise. The difference only shows
     * if `error_formats` is emptied, which would leave an error operation declaring nothing;
     * the resource list is then the safer of the two, since it is what this deployment
     * definitely serializes.
     *
     * Memoised: the kernel is resident under worker mode and the answer is a property of the
     * operation, not of the request, so building the metadata collection per request would
     * repeat identical work for the lifetime of the container. Safe for the same reason the
     * class docblock gives — what is cached cannot carry anything of one request into the next.
     *
     * @return list<string>|null
     */
    private function outputFormatsOf(string $resourceClass, string $operationName): ?array
    {
        // Keyed by both, though API Platform derives an operation name from its resource and so
        // makes it unique on its own: relying on that would be depending on a naming scheme
        // rather than on the lookup this actually performs.
        $key = $resourceClass . '::' . $operationName;

        if (\array_key_exists($key, $this->outputFormats)) {
            return $this->outputFormats[$key];
        }

        try {
            $operation = $this->resourceMetadataFactory->create($resourceClass)->getOperation($operationName);
        } catch (ResourceClassNotFoundException | OperationNotFoundException) {
            // A route naming metadata that does not exist. Falling back to the resource formats
            // keeps the version question answerable, and API Platform's own negotiation still
            // reports whatever is actually wrong with the request.
            //
            // Deliberately not memoised, and deliberately not `\Throwable`: a wider catch would
            // swallow a mis-decorated factory's TypeError as though it were a missing route,
            // and caching the miss would make one transient failure widen this operation's
            // waiver list for the rest of a resident worker's life.
            return null;
        }

        // Only an HTTP operation declares output formats; the base Operation does not, and a
        // route reaching here is always one of the former.
        $declared = $operation instanceof HttpOperation ? $operation->getOutputFormats() : null;

        return $this->outputFormats[$key] = $this->serializableMediaTypes($declared);
    }

    /**
     * The media types of `$declared` that this deployment can actually serialize, or null if
     * there are none.
     *
     * **Declared is not the same as serveable.** An operation lists the formats API Platform
     * ships for it — the `Error` resource names `jsonld` and `jsonapi` — while this project
     * registers an encoder for neither, having dropped the hypermedia formats deliberately. A
     * format key with no encoder cannot be serialized at all, so treating one as an alternative
     * the client offered waives the version and then 500s on the way out; `/errors/{status}`
     * with `application/ld+json` did exactly that.
     *
     * Filtered by *format key*, asking the serializer itself rather than keeping a list beside
     * it — the same reason `ApiFormatNegotiator` reads `api_platform.formats` instead of a copy:
     * a second list disagrees with reality the first time either changes, and here the
     * disagreement is silent in both directions (a key wrongly present waives and then 500s, one
     * wrongly absent refuses a request the route can serve).
     *
     * Two consequences worth stating: `application/problem+json` is serveable under the `json`
     * key even though it is not itself in `formats`, which is the case `/errors/{status}`
     * depends on; and `html` has no serializer encoder yet is kept, because an error route
     * renders it through Symfony's error renderer instead — the one exception, named here
     * rather than buried in a list.
     *
     * API Platform types `getOutputFormats()` as a bare `array`, so every value crossing into
     * typed code is narrowed here rather than asserted.
     *
     * @return list<string>|null
     */
    private function serializableMediaTypes(mixed $declared): ?array
    {
        if (!\is_array($declared)) {
            return null;
        }

        $serveable = [];

        foreach ($declared as $format => $mediaTypes) {
            if (!\is_string($format) || !\is_array($mediaTypes) || !$this->canEncode($format)) {
                continue;
            }

            foreach ($mediaTypes as $mediaType) {
                if (\is_string($mediaType)) {
                    $serveable[] = $mediaType;
                }
            }
        }

        $serveable = \array_values(\array_unique($serveable));

        return $serveable === [] ? null : $serveable;
    }

}
