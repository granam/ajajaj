<?php

declare(strict_types=1);

namespace Ajajaj\Api\QueryParameter;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Builds the declarations once at compile time, so a collision fails the build.
 *
 * The registry would detect a duplicate on its own, but only when something first asked it a
 * question — which in production is a request, in an environment already deployed. The
 * issue's requirement is that two modules declaring one name fail at container compile
 * rather than at runtime, and this pass is what turns the one into the other: it instantiates
 * every tagged declaration while the container is still being built, and lets
 * DuplicateQueryParameter escape.
 *
 * Instantiating them here is safe because a declaration is a description, not a service with
 * collaborators — it answers from constants. One that needed the container to be built before
 * it could say its own parameter names could not be checked before the container is built,
 * which is a reason to keep declarations inert rather than a reason to defer the check.
 */
final class QueryParameterRegistryPass implements CompilerPassInterface
{
    public const string TAG = 'ajajaj.api.query_parameters';

    public function process(ContainerBuilder $container): void
    {
        $declarations = [];

        foreach (\array_keys($container->findTaggedServiceIds(self::TAG)) as $serviceId) {
            $declarations[] = $this->declarationOf($container, $serviceId);
        }

        // Constructing it is the check: a duplicate throws here, while the container is
        // being compiled, and the build stops with both declaring classes named.
        new QueryParameterRegistry($declarations);
    }

    /**
     * A tagged service that cannot be checked fails the build rather than being skipped.
     *
     * Each branch below was a `continue`, which is the wrong shape for a guard on a
     * correctness check: skipping the one declaration this pass cannot resolve drops it from
     * the collision check while leaving it tagged and live, so the duplicate it takes part in
     * reaches runtime — the outcome the pass exists to prevent, arrived at silently.
     */
    private function declarationOf(ContainerBuilder $container, string $serviceId): DeclaresQueryParameters
    {
        // An alias makes getDefinition() throw ServiceNotFoundException, which reads as a
        // missing service rather than as a tag on the wrong kind of thing.
        if ($container->hasAlias($serviceId)) {
            throw new \LogicException(\sprintf(
                'The alias "%s" carries the "%s" tag. Tag the service it points at instead: a '
                . 'declaration has to be a class this pass can construct while compiling.',
                $serviceId,
                self::TAG,
            ));
        }

        $class = $container->getDefinition($serviceId)->getClass();

        if ($class === null) {
            throw new \LogicException(\sprintf(
                'The service "%s" carries the "%s" tag but its definition names no class, so '
                . 'its declarations cannot be checked for collisions before the build ends.',
                $serviceId,
                self::TAG,
            ));
        }

        if (!\is_a($class, DeclaresQueryParameters::class, allow_string: true)) {
            throw new \LogicException(\sprintf(
                'The service "%s" carries the "%s" tag but %s does not implement %s.',
                $serviceId,
                self::TAG,
                $class,
                DeclaresQueryParameters::class,
            ));
        }

        // Constructed here, while compiling, so a declaration cannot depend on anything: the
        // container does not exist yet. Checked rather than left to `new`, which would throw
        // ArgumentCountError naming neither the tag nor the rule — the one branch of this
        // method whose diagnosis was worse than its neighbours', for no reason but that PHP
        // happens to raise it first.
        $constructor = new \ReflectionClass($class)->getConstructor();

        if ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0) {
            throw new \LogicException(\sprintf(
                'The service "%s" carries the "%s" tag but %s needs %d constructor argument(s). '
                . 'A declaration is constructed while the container compiles, so it can take '
                . 'none — state it needs belongs in the QueryParameter list it returns.',
                $serviceId,
                self::TAG,
                $class,
                $constructor->getNumberOfRequiredParameters(),
            ));
        }

        return new $class();
    }
}
