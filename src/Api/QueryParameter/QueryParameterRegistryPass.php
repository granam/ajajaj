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
            $class = $container->getDefinition($serviceId)->getClass();

            if ($class === null || !\is_a($class, DeclaresQueryParameters::class, allow_string: true)) {
                continue;
            }

            $declaration = new $class();
            $declarations[] = $declaration;
        }

        // Constructing it is the check: a duplicate throws here, while the container is
        // being compiled, and the build stops with the two declaring classes named.
        new QueryParameterRegistry($declarations);
    }
}
