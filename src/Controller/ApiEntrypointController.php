<?php

declare(strict_types=1);

namespace Ajajaj\Controller;

use Ajajaj\Api\ApiVersion;
use Ajajaj\Api\ApiVersionNegotiator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The API root. Serves as the discovery document once there are resources to list,
 * and for now proves that version negotiation works end to end.
 *
 * Note the path: "/", not "/api/v1". The whole application is the API, so a prefix
 * would repeat itself on every route, and the version travels in the Accept header
 * so that resource URLs stay stable when a new version ships.
 */
#[AsController]
final class ApiEntrypointController
{
    public function __construct(
        private readonly ApiVersionNegotiator $versionNegotiator,
    ) {
    }

    #[Route('/', name: 'api_entrypoint', methods: ['GET'])]
    public function __invoke(Request $request): JsonResponse
    {
        $version = $this->versionNegotiator->negotiate($request);

        $response = new JsonResponse([
            'api' => 'ajajaj',
            'version' => $version->value,
            'media_type' => $version->mediaType(),
            'supported_versions' => \array_map(
                static fn (ApiVersion $supported): string => $supported->mediaType(),
                ApiVersion::cases(),
            ),
            'resources' => new \stdClass(),
        ]);

        // Tells caches that a response for this URL varies by requested version, so a
        // v1 body is never served to a client that asked for v2.
        $response->setVary('Accept');
        $response->headers->set('Content-Type', $version->mediaType());

        return $response;
    }
}
