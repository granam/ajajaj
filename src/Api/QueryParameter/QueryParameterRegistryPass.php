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
 * QueryParameterDeclaredTwice escape.
 *
 * Instantiating them here is safe because a declaration is a description, not a service with
 * collaborators — it answers from constants. One that needed the container to be built before
 * it could say its own parameter names could not be checked before the container is built,
 * which is a reason to keep declarations inert rather than a reason to defer the check.
 */
class QueryParameterRegistryPass implements CompilerPassInterface
{
    public const string TAG = 'ajajaj.api.query_parameter_declaration';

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

        $definition = $container->getDefinition($serviceId);
        $class = $definition->getClass();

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
        // ArgumentCountError or Error naming neither the tag nor the rule — the one branch of
        // this method whose diagnosis was worse than its neighbours', for no reason but that
        // PHP happens to raise it first.
        $reflection = new \ReflectionClass($class);

        // `isInstantiable()` rather than a check on the constructor's arity alone, which
        // answered only the shape that prompted it. An abstract class and one hiding its
        // constructor behind a static factory both report zero required parameters and both
        // die on `new` — the singleton is the realistic one, since making a declaration
        // `private __construct` + `static create()` is an ordinary thing to do to a class
        // nobody should instantiate twice.
        if (!$reflection->isInstantiable()) {
            throw new \LogicException(\sprintf(
                'The service "%s" carries the "%s" tag but %s cannot be constructed — it is '
                . 'abstract, or its constructor is not public. A declaration is built while the '
                . 'container compiles, so it must be a plain instantiable class.',
                $serviceId,
                self::TAG,
                $class,
            ));
        }

        $constructor = $reflection->getConstructor();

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

        // Arguments the definition carries are refused rather than ignored, and this is the
        // one that would have been silent. `new $class()` cannot pass them, so a declaration
        // configured with `arguments: ['wholesale']` and an *optional* parameter is built here
        // with the default — and the collision check then runs against different parameter
        // names than the service the container later builds for real. A duplicate introduced
        // by the configured argument would walk straight past the check this pass exists to be.
        $arguments = $definition->getArguments();

        if ($arguments !== []) {
            throw new \LogicException(\sprintf(
                'The service "%s" carries the "%s" tag but its definition passes %d argument(s), '
                . 'which this pass cannot apply: it builds the declaration itself, while the '
                . 'container compiles. The names it would then check would not be the ones the '
                . 'container builds at runtime.',
                $serviceId,
                self::TAG,
                \count($arguments),
            ));
        }

        return new $class();
    }
}
