<?php

declare(strict_types=1);

namespace Ajajaj\Worker;

use Symfony\Component\DependencyInjection\Argument\ArgumentInterface;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Contracts\Service\ResetInterface;

/**
 * A shared service may not hold mutable state unless it can be reset.
 *
 * Production runs FrankenPHP in worker mode, so a shared service is one instance for the
 * life of the worker: anything it writes to a property outlives the request that wrote it
 * and is read by the next one, which is a different customer's. The failure is quiet —
 * `LocaleChainTranslationResolver` memoised the locale table and answered later requests
 * with a stale fallback chain, a well-formed 200 in the wrong language — and no test could
 * see it, because dev and the test kernel both hand out a fresh container per request.
 *
 * Three ways to satisfy it, and the first is much the best: make the class `readonly`, so
 * PHP enforces the property at every call site rather than a check doing it here. Failing
 * that, implement {@see ResetInterface} — `autoconfigure` adds `kernel.reset`, and the
 * kernel clears the service between requests. {@see StatelessService} is the escape hatch
 * for state derived from the build rather than the request, and it costs a written reason.
 *
 * Checked at compile time so it fails a build rather than a request, and so it holds for a
 * shop built *on* this core: a plugin registering a stateful service into the container
 * meets the same rule as a core one, without its author having to know the rule exists.
 *
 * Only *shared* services are checked. A non-shared one is constructed per injection, so it
 * cannot carry anything between requests, and the whole class of concern is absent.
 *
 * The check sees properties, not what they point at, so a `readonly` class holding a
 * mutable collaborator still passes. That is a deliberate floor rather than an oversight:
 * nothing at compile time can see inside an injected object, and guessing would refuse
 * ordinary services. This catches the shape the defect actually took.
 */
final class StatelessResidentServicesPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $offences = [];

        foreach ($container->getDefinitions() as $serviceId => $definition) {
            $offence = $this->offenceIn($container, $serviceId, $definition);

            if ($offence !== null) {
                $offences[] = $offence;
            }
        }

        if ($offences === []) {
            return;
        }

        throw new StatefulResidentService(\sprintf(
            "%d shared service(s) keep mutable state that would outlive their request under "
            . "worker mode:\n\n%s\n\nMake the class readonly, or implement %s, or — if the state "
            . 'is derived from the build rather than the request — declare #[%s(because: \'…\')].',
            \count($offences),
            \implode("\n", $offences),
            ResetInterface::class,
            StatelessService::class,
        ));
    }

    private function offenceIn(ContainerBuilder $container, string $serviceId, Definition $definition): ?string
    {
        if (!$definition->isShared() || $definition->isAbstract() || $definition->isSynthetic()) {
            return null;
        }

        $class = $definition->getClass();

        if ($class === null || !\str_starts_with($class, 'Ajajaj\\')) {
            return null;
        }

        // Tolerates a class whose parent is not installed (a fixture without the dev packages),
        // which loading directly, as class_exists() does, turns into a fatal error.
        $reflection = $container->getReflectionClass($class, false);

        if ($reflection === null) {
            return null;
        }

        // Autowiring registers every class under the PSR-4 root as a candidate definition,
        // so entities, DTOs and exceptions are all in here — none of them are ever fetched
        // as a service. Checking them would report an entity's own fields as worker state
        // and make the rule absurd, so the question asked is whether anything actually
        // resolves this id.
        if (!$this->isReachable($container, $serviceId)) {
            return null;
        }

        if ($reflection->isReadOnly() || $reflection->implementsInterface(ResetInterface::class)) {
            return null;
        }

        if ($reflection->getAttributes(StatelessService::class) !== []) {
            return null;
        }

        $mutable = $this->mutablePropertiesOf($reflection);

        if ($mutable === []) {
            return null;
        }

        return \sprintf('  %s (%s): %s', $serviceId, $class, \implode(', ', $mutable));
    }

    /**
     * A definition nothing can reach is a by-product of PSR-4 discovery rather than a
     * service. Public ones are reachable by id, and an alias is how a type-hint reaches a
     * dotted id — which is how every service in this project is wired.
     *
     * The indirect shapes matter more here than the direct ones, because they are how this
     * core's own seams are wired: a hook reached through a tagged iterator, the idempotency
     * store reached through a service locator, anything reached through `decorates:`.
     * Missing them would exempt precisely the extension points a plugin author writes.
     */
    private function isReachable(ContainerBuilder $container, string $serviceId): bool
    {
        $subject = $container->getDefinition($serviceId);

        if ($subject->isPublic()) {
            return true;
        }

        // Only a tag something actually collects, never "has any tag at all". Doctrine tags
        // every entity for its mapping, so the broader test swept in every entity in the
        // catalogue and would have failed a downstream build over an entity's own fields —
        // caught by compiling the real container, having looked right in isolation.
        if ($this->isCollectedByTag($container, $subject)) {
            return true;
        }

        foreach ($container->getAliases() as $alias) {
            if ((string) $alias === $serviceId) {
                return true;
            }
        }

        foreach ($container->getDefinitions() as $definition) {
            if (($definition->getDecoratedService()[0] ?? null) === $serviceId) {
                return true;
            }

            if (\in_array($serviceId, $this->referencedIdsOf($definition), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A tagged iterator or locator names the tag it gathers, so the question is whether any
     * definition asks for one this service carries — which is what "collected" means. A tag
     * nobody gathers is metadata for something else entirely (Doctrine's entity mapping,
     * the autoconfigured `container.*` bookkeeping), and says nothing about whether this is
     * a service anyone fetches.
     */
    private function isCollectedByTag(ContainerBuilder $container, Definition $subject): bool
    {
        $tags = \array_keys($subject->getTags());

        if ($tags === []) {
            return false;
        }

        foreach ($container->getDefinitions() as $definition) {
            foreach ($this->gatheredTagsOf($definition) as $gathered) {
                if (\in_array($gathered, $tags, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function gatheredTagsOf(Definition $definition): array
    {
        $arguments = $definition->getArguments();

        foreach ($definition->getMethodCalls() as $call) {
            $arguments = \array_merge($arguments, $call[1] ?? []);
        }

        return $this->gatheredTagsIn($arguments);
    }

    /**
     * @param iterable<mixed> $values
     *
     * @return list<string>
     */
    private function gatheredTagsIn(iterable $values): array
    {
        $tags = [];

        foreach ($values as $value) {
            if ($value instanceof TaggedIteratorArgument) {
                $tags[] = $value->getTag();
            } elseif ($value instanceof ArgumentInterface) {
                $tags = \array_merge($tags, $this->gatheredTagsIn($value->getValues()));
            } elseif ($value instanceof Definition) {
                $tags = \array_merge($tags, $this->gatheredTagsOf($value));
            } elseif (\is_iterable($value)) {
                $tags = \array_merge($tags, $this->gatheredTagsIn($value));
            }
        }

        return $tags;
    }

    /**
     * @return list<string>
     */
    private function referencedIdsOf(Definition $definition): array
    {
        $arguments = $definition->getArguments();

        foreach ($definition->getMethodCalls() as $call) {
            $arguments = \array_merge($arguments, $call[1] ?? []);
        }

        // A factory and a configurator both legitimately take [new Reference('id'), 'method'],
        // and a service reachable only that way is as reachable as any other.
        foreach ([$definition->getFactory(), $definition->getConfigurator()] as $callable) {
            if (\is_array($callable)) {
                $arguments = \array_merge($arguments, $callable);
            }
        }

        return $this->referencesIn(\array_merge($arguments, $definition->getProperties()));
    }

    /**
     * References hide inside argument *objects* as well as in arrays, and
     * `array_walk_recursive` does not descend into an object — so a service locator would
     * report every service it wires as unreachable. The idempotency store is reached
     * exactly that way.
     *
     * `ServiceClosureArgument` is the one that is easy to miss and the one that matters:
     * `ServiceLocatorTagPass` runs during optimization, before this pass, and rewrites a
     * `!service_locator` into a generated definition whose map holds *closure-wrapped*
     * references. Unwrapping only the pre-resolution shape therefore misses every locator
     * as it actually exists by the time this runs.
     *
     * @param iterable<mixed> $values
     *
     * @return list<string>
     */
    private function referencesIn(iterable $values): array
    {
        $ids = [];

        foreach ($values as $value) {
            if ($value instanceof Reference) {
                $ids[] = (string) $value;
            } elseif ($value instanceof ServiceClosureArgument) {
                $ids = \array_merge($ids, $this->referencesIn($value->getValues()));
            } elseif ($value instanceof ArgumentInterface) {
                $ids = \array_merge($ids, $this->referencesIn($value->getValues()));
            } elseif ($value instanceof Definition) {
                $ids = \array_merge($ids, $this->referencedIdsOf($value));
            } elseif (\is_iterable($value)) {
                $ids = \array_merge($ids, $this->referencesIn($value));
            }
        }

        return $ids;
    }

    /**
     * Inherited state counts, and is named by the class that declares it.
     *
     * Skipping it entirely was the first attempt, reasoning that a parent's property is the
     * parent's problem — which holds only when the parent is itself a checked service. An
     * abstract base is never registered, so a subclass inheriting all its state declared
     * nothing and passed: `abstract class CachingResolver { protected ?array $memo; }` with
     * a service extending it is exactly the leak this exists to catch.
     *
     * State inherited from *outside* `Ajajaj\` is excluded, because it is not ours to fix.
     * A Doctrine fixture inherits `$referenceRepository` from `AbstractFixture`, and no
     * amount of readonly or reset on our subclass changes that — demanding it would leave a
     * downstream shop unable to build with an ordinary vendor base class.
     *
     * @param \ReflectionClass<object> $reflection
     *
     * @return list<string>
     */
    private function mutablePropertiesOf(\ReflectionClass $reflection): array
    {
        $mutable = [];

        foreach ($reflection->getProperties() as $property) {
            if ($property->isStatic() || $property->isReadOnly()) {
                continue;
            }

            $declaredBy = $property->getDeclaringClass()->getName();

            if (!\str_starts_with($declaredBy, 'Ajajaj\\')) {
                continue;
            }

            $mutable[] = $declaredBy === $reflection->getName()
                ? $property->getName()
                : $property->getName() . ' (from ' . $declaredBy . ')';
        }

        return $mutable;
    }
}
