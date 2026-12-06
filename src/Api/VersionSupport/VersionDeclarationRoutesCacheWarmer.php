<?php

declare(strict_types=1);

namespace Ajajaj\Api\VersionSupport;

use Ajajaj\Api\VersionSupport\Exceptions\DeclaredOperationNotFound;
use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * Refuses a declaration naming an operation no route has: it would narrow nothing, silently.
 *
 * A warmer rather than the compiler pass because routes are loaded only after the container is
 * built. It reliably gates `cache:warmup` (the image build, `make ci`) and its test; on a dev boot
 * it fails only the first request, as the container is already saved by then.
 */
readonly class VersionDeclarationRoutesCacheWarmer implements CacheWarmerInterface
{
    /**
     * @param iterable<DeclaresApiVersions> $declarations
     */
    public function __construct(
        private RouterInterface $router,
        private iterable $declarations,
    ) {}

    public function isOptional(): bool
    {
        return false;
    }

    /**
     * @throws DeclaredOperationNotFound
     */
    public function warmUp(string $cacheDir, ?string $buildDir = null): array
    {
        $routes = $this->router->getRouteCollection();

        foreach ($this->declarations as $declaration) {
            foreach ($declaration->producibleVersions() as $producible) {
                if ($routes->get($producible->operation) === null) {
                    throw new DeclaredOperationNotFound($producible->operation, $declaration::class);
                }
            }
        }

        return [];
    }
}
