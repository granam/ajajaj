<?php

declare(strict_types=1);

namespace Ajajaj;

use Ajajaj\Api\Problem\ProblemTypeRegistryPass;
use Ajajaj\Api\QueryParameter\QueryParameterRegistryPass;
use Ajajaj\Api\VersionSupport\ApiVersionSupportPass;
use Ajajaj\Authorization\Permission\PermissionRegistryPass;
use Ajajaj\Ordering\OrderedDecoratorPass;
use Ajajaj\Ordering\OrderedListenerPass;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait {
        configureContainer as private configureStandardContainer;
    }

    /**
     * `config/overrides/` is where a port or a shop re-points a service id. It loads last
     * because `services.yaml` overwrites a definition made in `config/packages/`, and the only
     * later file in the test environment is the core's own `services_test.yaml`.
     */
    protected function configureContainer(ContainerConfigurator $container): void
    {
        $this->configureStandardContainer($container);
        $container->import($this->getConfigDir() . '/{overrides}/*.{php,yaml}');
    }

    /**
     * Read-only build artefacts: the compiled container, routing and metadata caches.
     * Baked into the production image and never written at runtime, which is what
     * lets opcache cache them under validate_timestamps=0.
     *
     * Symfony's default returns getCacheDir(), which puts these in the same directory
     * as the cache pools — and the pools must stay writable. Separating them keeps the
     * mutable half on a volume while this half stays immutable inside the image.
     *
     * Returns the inherited default unless APP_BUILD_DIR is set, so a plain checkout
     * and the dev container keep Symfony's single-directory behaviour.
     */
    public function getBuildDir(): string
    {
        $buildDir = $_ENV['APP_BUILD_DIR'] ?? $_SERVER['APP_BUILD_DIR'] ?? null;

        if (!is_string($buildDir) || $buildDir === '') {
            return $this->getCacheDir();
        }

        return $buildDir . '/' . $this->environment;
    }

    /**
     * Two modules claiming one declared name stop the build rather than the request.
     *
     * Each registry would catch it either way, but only once something asked it a question —
     * which in production is a request against an already-deployed container. Compiling the
     * declarations here moves that to the build, where a misconfiguration belongs. For
     * permissions the question being asked at runtime is whether someone may write, so the
     * gap between the two is the difference between a failed deploy and a wrong answer.
     */
    protected function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new QueryParameterRegistryPass());
        $container->addCompilerPass(new ApiVersionSupportPass());
        $container->addCompilerPass(new PermissionRegistryPass());
        $container->addCompilerPass(new ProblemTypeRegistryPass());

        // The default TYPE_BEFORE_OPTIMIZATION is what makes this work: Symfony resolves
        // decoration in DecoratorServicePass, which runs in the *optimization* stage and
        // consumes the priorities written here. Emitting them any later would set a number on
        // a definition whose decoration had already been resolved — no error, and no effect.
        $container->addCompilerPass(new OrderedDecoratorPass());

        // Emits kernel.event_listener tags, so it has to run before whatever reads them:
        // FrameworkBundle registers RegisterListenersPass at TYPE_BEFORE_REMOVING, two stages
        // after this default one, so a tag added here is still picked up.
        $container->addCompilerPass(new OrderedListenerPass());
    }
}
