<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Liveness endpoint, and for now the only route. It exists to prove the stack end to
 * end — worker mode, the compiled container, the build/cache split — rather than to
 * be a template for real endpoints.
 *
 * Deliberately NOT part of the versioned API surface. Its consumers are infrastructure
 * — the Docker healthcheck, Kubernetes probes, load balancers — not API clients. They
 * cannot negotiate a media type and must not break when the API version changes, so
 * this route ignores version negotiation entirely and always answers plain
 * application/json.
 *
 * It reports only what it can actually observe from inside the process. Backing
 * services are deliberately not probed here: a health check that claims a dependency
 * is up without asking it is worse than no check at all, and asking properly needs
 * clients (Doctrine, Valkey, Elasticsearch) that are not installed yet.
 */
#[AsController]
final class HealthController
{
    public function __construct(
        private readonly KernelInterface $kernel,
    ) {
    }

    #[Route('/health', name: 'health', methods: ['GET'])]
    public function __invoke(): JsonResponse
    {
        return new JsonResponse([
            'status' => 'ok',
            'application' => 'ajajaj',
            'environment' => $this->kernel->getEnvironment(),
            'php' => \PHP_VERSION,
            'symfony' => \Symfony\Component\HttpKernel\Kernel::VERSION,
            'worker_mode' => \function_exists('frankenphp_handle_request'),
            'opcache' => [
                'validate_timestamps' => (bool) \ini_get('opcache.validate_timestamps'),
                'preloaded_scripts' => $this->countPreloadedScripts(),
            ],
            'directories' => [
                'build_dir' => $this->kernel->getBuildDir(),
                'cache_dir' => $this->kernel->getCacheDir(),
                'split' => $this->kernel->getBuildDir() !== $this->kernel->getCacheDir(),
            ],
        ]);
    }

    private function countPreloadedScripts(): int
    {
        if (!\function_exists('opcache_get_status')) {
            return 0;
        }

        $status = \opcache_get_status(false);

        return \is_array($status) ? \count($status['preload_statistics']['scripts'] ?? []) : 0;
    }
}
