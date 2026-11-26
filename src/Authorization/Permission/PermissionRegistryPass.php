<?php

declare(strict_types=1);

namespace Ajajaj\Authorization\Permission;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Builds the vocabulary once at compile time, so a collision fails the build.
 *
 * The vocabulary would detect a duplicate on its own, but only when something first asked
 * it a question — which in production is a request, against an already-deployed container,
 * and the question being asked is whether someone may write to the catalogue. This pass
 * turns that into a build failure: it constructs every tagged declaration while the
 * container is still being built and lets {@see Exceptions\PermissionDeclaredTwice} escape.
 *
 * Constructing them here is safe because a declaration is a description, not a service with
 * collaborators — it answers from constants. One that needed the container to be built
 * before it could name its own permissions could not be checked before the container is
 * built, which is a reason to keep declarations inert rather than a reason to defer the check.
 *
 * The same shape as QueryParameterRegistryPass, and deliberately so: two mechanisms that
 * differ only in what they collect should not differ in how they fail.
 */
class PermissionRegistryPass implements CompilerPassInterface
{
    public const string TAG = 'ajajaj.authorization.permission_declaration';

    public function process(ContainerBuilder $container): void
    {
        $declarations = [];

        foreach (\array_keys($container->findTaggedServiceIds(self::TAG)) as $serviceId) {
            $declarations[] = $this->declarationOf($container, $serviceId);
        }

        // Constructing it is the check: a duplicate throws here, while the container is
        // being compiled, and the build stops with both declaring classes named.
        new PermissionRegistry($declarations);
    }

    /**
     * A tagged service that cannot be checked fails the build rather than being skipped.
     *
     * Every branch below is a throw rather than a `continue`, which is the shape a guard on
     * a correctness check has to have: skipping the one declaration this pass cannot
     * resolve drops it from the collision check while leaving it tagged and live, so the
     * duplicate it takes part in reaches runtime — the outcome the pass exists to prevent,
     * arrived at silently.
     */
    private function declarationOf(ContainerBuilder $container, string $serviceId): DeclaresPermissions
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
                'The service "%s" carries the "%s" tag but its definition names no class, so its '
                . 'declarations cannot be checked for collisions before the build ends.',
                $serviceId,
                self::TAG,
            ));
        }

        if (!\is_a($class, DeclaresPermissions::class, allow_string: true)) {
            throw new \LogicException(\sprintf(
                'The service "%s" carries the "%s" tag but %s does not implement %s.',
                $serviceId,
                self::TAG,
                $class,
                DeclaresPermissions::class,
            ));
        }

        $reflection = new \ReflectionClass($class);

        // isInstantiable() rather than a check on the constructor's arity alone: an
        // abstract class and one hiding its constructor behind a static factory both
        // report zero required parameters and both die on `new`.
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
                . 'none — state it needs belongs in the permissions it returns.',
                $serviceId,
                self::TAG,
                $class,
                $constructor->getNumberOfRequiredParameters(),
            ));
        }

        // Anything that makes `new $class()` a different object from the one the container
        // will build is refused, and this is the family of checks that would otherwise be
        // silent: the pass would check one set of names and the container serve another, so
        // a genuine collision between the *runtime* names walks straight past the check this
        // pass exists to be.
        //
        // They have to be listed rather than inferred from one another: a definition
        // carrying no constructor arguments still says nothing about the rest. Setter
        // injection is the realistic one — `calls:` on a declaration with an optional
        // constructor argument is an ordinary thing to write, and it changes the declared
        // names without touching `arguments:` at all.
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
                self::TAG,
                \implode(', and ', $divergences),
                $class,
            ));
        }

        return new $class();
    }
}
