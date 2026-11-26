<?php

declare(strict_types=1);

namespace Ajajaj\Api\QueryParameter;

use Ajajaj\DependencyInjection\CompileTimeDeclarationPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * Builds the declarations once at compile time, so a collision fails the build.
 *
 * The registry would detect a duplicate on its own, but only when something first asked it a
 * question — which in production is a request, in an environment already deployed. The
 * issue's requirement is that two modules declaring one name fail at container compile
 * rather than at runtime, and this pass is what turns the one into the other: it instantiates
 * every tagged declaration while the container is still being built, and lets
 * QueryParameterDeclaredTwice escape.
 *
 * Instantiating them here is safe because a declaration is a description, not a service with
 * collaborators — it answers from constants. One that needed the container to be built before
 * it could say its own parameter names could not be checked before the container is built,
 * which is a reason to keep declarations inert rather than a reason to defer the check.
 */
class QueryParameterRegistryPass extends CompileTimeDeclarationPass
{
    public const string TAG = 'ajajaj.api.query_parameter_declaration';

    public function process(ContainerBuilder $container): void
    {
        // Constructing it is the check: a duplicate throws here, while the container is
        // being compiled, and the build stops with both declaring classes named.
        new QueryParameterRegistry($this->declarations($container, self::TAG, DeclaresQueryParameters::class));
    }

    protected function whereDeclarationStateBelongs(): string
    {
        return 'the QueryParameter list it returns';
    }

    /**
     * Only arguments are refused here. `new $class()` cannot pass them, so an optional one would
     * be checked with its default while the container serves the names the real argument gives.
     */
    protected function refuseDivergingDefinition(
        Definition $definition,
        string $serviceId,
        string $tag,
        string $class,
    ): void {
        $arguments = $definition->getArguments();

        if ($arguments !== []) {
            throw new \LogicException(\sprintf(
                'The service "%s" carries the "%s" tag but its definition passes %d argument(s), '
                . 'which this pass cannot apply: it builds the declaration itself, while the '
                . 'container compiles. The names it would then check would not be the ones the '
                . 'container builds at runtime.',
                $serviceId,
                $tag,
                \count($arguments),
            ));
        }
    }
}
