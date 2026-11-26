<?php

declare(strict_types=1);

namespace Ajajaj\DependencyInjection;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * A pass that builds tagged declarations while the container compiles, so that a collision fails
 * the build. One it cannot build is refused: skipped, it would stay live and never be checked.
 */
abstract class CompileTimeDeclarationPass implements CompilerPassInterface
{
    /**
     * @template TDeclaration of object
     *
     * @param class-string<TDeclaration> $interface
     *
     * @return list<TDeclaration>
     */
    protected function declarations(ContainerBuilder $container, string $tag, string $interface): array
    {
        $declarations = [];

        foreach (\array_keys($container->findTaggedServiceIds($tag)) as $serviceId) {
            // An alias makes getDefinition() throw ServiceNotFoundException, which reads as a
            // missing service rather than as a tag on the wrong kind of thing.
            if ($container->hasAlias($serviceId)) {
                throw new \LogicException(\sprintf(
                    'The alias "%s" carries the "%s" tag. Tag the service it points at instead: a '
                    . 'declaration has to be a class this pass can construct while compiling.',
                    $serviceId,
                    $tag,
                ));
            }

            $definition = $container->getDefinition($serviceId);
            $class = $definition->getClass();

            if ($class === null) {
                throw new \LogicException(\sprintf(
                    'The service "%s" carries the "%s" tag but its definition names no class, so its '
                    . 'declarations cannot be checked for collisions before the build ends.',
                    $serviceId,
                    $tag,
                ));
            }

            if (!\is_a($class, $interface, allow_string: true)) {
                throw new \LogicException(\sprintf(
                    'The service "%s" carries the "%s" tag but %s does not implement %s.',
                    $serviceId,
                    $tag,
                    $class,
                    $interface,
                ));
            }

            $this->refuseUnbuildableClass($serviceId, $tag, $class);
            $this->refuseDivergingDefinition($definition, $serviceId, $tag, $class);

            $declarations[] = new $class();
        }

        return $declarations;
    }

    /** Completes "state it needs belongs in …" for a declaration asking for arguments. */
    abstract protected function whereDeclarationStateBelongs(): string;

    /**
     * Anything making `new $class()` differ from what the container builds lets the names checked
     * differ from the names served. Setter injection changes them without touching `arguments:`.
     */
    protected function refuseDivergingDefinition(
        Definition $definition,
        string $serviceId,
        string $tag,
        string $class,
    ): void {
        $divergences = \array_keys(\array_filter([
            'passes constructor arguments' => $definition->getArguments() !== [],
            'configures method calls' => $definition->getMethodCalls() !== [],
            'is built by a factory' => $definition->getFactory() !== null,
            'is synthetic, so the container never builds it from this class' => $definition->isSynthetic(),
            'is abstract, so it is a template rather than a service' => $definition->isAbstract(),
        ]));

        if ($divergences !== []) {
            throw new \LogicException(\sprintf(
                'The service "%s" carries the "%s" tag but its definition %s, which this pass '
                . 'cannot reproduce: it builds the declaration itself, with `new %s()`, while the '
                . 'container compiles. The names it checked would not be the ones the container '
                . 'builds at runtime — so a collision between the real names would go unnoticed. '
                . 'A declaration must be a plain class that answers from constants.',
                $serviceId,
                $tag,
                \implode(', and ', $divergences),
                $class,
            ));
        }
    }

    /** @param class-string $class */
    private function refuseUnbuildableClass(string $serviceId, string $tag, string $class): void
    {
        $reflection = new \ReflectionClass($class);

        // Not the constructor's arity alone: an abstract class and one hiding its constructor
        // behind a static factory both report no required parameter, and both die on `new`.
        if (!$reflection->isInstantiable()) {
            throw new \LogicException(\sprintf(
                'The service "%s" carries the "%s" tag but %s cannot be constructed — it is '
                . 'abstract, or its constructor is not public. A declaration is built while the '
                . 'container compiles, so it must be a plain instantiable class.',
                $serviceId,
                $tag,
                $class,
            ));
        }

        $constructor = $reflection->getConstructor();

        if ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0) {
            throw new \LogicException(\sprintf(
                'The service "%s" carries the "%s" tag but %s needs %d constructor argument(s). '
                . 'A declaration is constructed while the container compiles, so it can take '
                . 'none — state it needs belongs in %s.',
                $serviceId,
                $tag,
                $class,
                $constructor->getNumberOfRequiredParameters(),
                $this->whereDeclarationStateBelongs(),
            ));
        }
    }
}
