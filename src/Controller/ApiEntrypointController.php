<?php

declare(strict_types=1);

namespace Ajajaj\Controller;

use Ajajaj\Api\AlsoServedMediaTypes;
use Ajajaj\Api\ApiVersion;
use Ajajaj\Api\ContentNegotiationListener;
use Ajajaj\Api\VersionSupport\ApiVersionSupport;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The API root. Serves as the discovery document once there are resources to list,
 * and for now proves that version negotiation works end to end.
 *
 * Note the path: "/", not "/api/v1". The whole application is the API, so a prefix
 * would repeat itself on every route, and the version travels in the Accept header
 * so that resource URLs stay stable when a new version ships.
 *
 * A browser, preferring HTML to JSON, is shown the API documentation here instead: the root is
 * the API, so it is where a person opening it should land.
 */
#[AsController]
readonly class ApiEntrypointController
{
    public const string ROUTE = 'api_entrypoint';

    private const string HTML = 'text/html';

    public function __construct(
        private ApiVersionSupport $versionSupport,
        private HttpKernelInterface $httpKernel,
    ) {}

    #[Route('/', name: self::ROUTE, methods: ['GET'], defaults: [AlsoServedMediaTypes::DEFAULT => [self::HTML]])]
    public function __invoke(Request $request): Response
    {
        if ($request->attributes->get(ContentNegotiationListener::NEGOTIATED_MEDIA_TYPE) === self::HTML) {
            return $this->documentation($request);
        }

        // ContentNegotiationListener has already settled this, against the format list that
        // governs this route; asking again would repeat the question with no way of knowing
        // which list applied.
        //
        // Absent only if the listener did not run, which cannot happen for this route today: it
        // is tagged after the router on every main request, and `/` is not an unversioned
        // route. So this refuses rather than defaults — a listener unregistered or reordered
        // below the controller would otherwise make `/` report v1 for every request including
        // one asking for v9, which is the whole of what this endpoint publishes, silently
        // wrong. An assert() would not do: it is compiled out in prod, exactly where the
        // silence would land.
        $version = $request->attributes->get(ContentNegotiationListener::NEGOTIATED_VERSION);

        if (!$version instanceof ApiVersion) {
            throw new \LogicException(\sprintf(
                'No API version on the request. %s must run before this controller.',
                ContentNegotiationListener::class,
            ));
        }

        $response = new JsonResponse([
            'api' => 'ajajaj',
            'version' => $version->value,
            'mediaType' => $version->mediaType(),
            // Only what every endpoint can produce: a version some endpoint refuses is not one a
            // client can pin to.
            'supportedVersions' => \array_map(
                static fn(ApiVersion $supported): string => $supported->mediaType(),
                $this->versionSupport->commonVersions(),
            ),
            'resources' => new \stdClass(),
        ]);

        // Tells caches that a response for this URL varies by requested version, so a
        // v1 body is never served to a client that asked for v2.
        $response->setVary('Accept');
        $response->headers->set('Content-Type', $version->mediaType());

        return $response;
    }

    /**
     * Handed to API Platform's own documentation action, as a sub-request so the page is what
     * `/openapi` renders. One URL with two bodies, so caches must key on `Accept`.
     */
    private function documentation(Request $request): Response
    {
        $documentation = $request->duplicate(attributes: [
            '_controller' => 'api_platform.action.documentation',
            '_format' => 'html',
            '_api_respond' => true,
            // The page links each format of the specification through its own route.
            '_route' => 'api_doc',
            '_route_params' => [],
        ]);
        // Settled already. The action would negotiate the header again, with a library that reads
        // a media-range parameter (`text/html;charset=utf-8`) as a constraint and refuses.
        $documentation->headers->set('Accept', self::HTML);

        $response = $this->httpKernel->handle($documentation, HttpKernelInterface::SUB_REQUEST);
        $response->setVary('Accept', replace: false);

        return $response;
    }
}
