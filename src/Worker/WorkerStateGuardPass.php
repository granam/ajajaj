<?php

declare(strict_types=1);

namespace Ajajaj\Worker;

use Ajajaj\Worker\Exceptions\ChildOfSafeClassNotFlagged;
use Ajajaj\Worker\Exceptions\ServiceKeepsUnsafeState;
use Symfony\Component\DependencyInjection\Argument\ArgumentInterface;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Contracts\Service\ResetInterface;

/**
 * No state may outlive its request unless something resets it or the project says it is safe.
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
 * that, implement {@see ResetInterface} on a service tagged `kernel.reset`, which
 * `autoconfigure` adds: the kernel then clears it between requests. It passes whole, statics
 * included, so `reset()` has to clear those too, though it runs only on an instance that was
 * built. Or say that keeping it is fine, with
 * {@see SafeToKeepBetweenRequests} on one property, or on a class for all of them. A class
 * below one flagged that way must say whether it holds there too, so it fails the build until
 * it is flagged itself, safe or {@see NotSafeToKeepBetweenRequests}.
 *
 * Checked at compile time so it fails a build rather than a request, and so it holds for a
 * shop built *on* this core: the shop's own services meet the same rule as the core's,
 * without their author having to know it exists. {@see StateGuardRules} decides what is
 * looked at, and {@see AjajajStateGuardBundle} registers this pass.
 *
 * Instance properties are checked only on a *shared* service: a non-shared one is constructed
 * per injection. One that a shared service holds lives as long as its holder, which the pass
 * does not follow. A static property belongs to the class, so it is checked on every class the
 * container registers, shared, reachable or neither.
 *
 * The check sees properties, not what they point at, so a `readonly` class holding a
 * mutable collaborator still passes. That is a deliberate floor rather than an oversight:
 * nothing at compile time can see inside an injected object, and guessing would refuse
 * ordinary services. This catches the shape the defect actually took.
 */
class WorkerStateGuardPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $rules = StateGuardRules::fromContainer($container);
        $questions = [];
        $offences = [];

        foreach ($container->getDefinitions() as $serviceId => $definition) {
            $reflection = StateGuardRules::classOf($container, $definition);

            if ($reflection === null) {
                continue;
            }

            $questions += $this->unansweredIn($rules, $reflection);
            $offence = $this->offenceIn($container, $rules, $serviceId, $definition, $reflection);

            if ($offence !== null) {
                $offences[] = $offence;
            }
        }

        // First, because the answers decide what of those classes is checked.
        if ($questions !== []) {
            throw new ChildOfSafeClassNotFlagged(\sprintf(
                "%d class(es) extend a class flagged safe to keep between requests, and have to say "
                . "whether that holds for them too:\n\n%s\n\nMark each #[%s] if any following request "
                . 'can safely reuse all it keeps, inherited properties included, or #[%s] to have its '
                . 'state checked; what such a parent keeps in private properties stays safe either way. '
                . 'For code you cannot change, flag it under ajajaj_state_guard.safe_to_keep_between_requests '
                . 'or ajajaj_state_guard.not_safe_to_keep_between_requests (docs/worker-state-guard.md).',
                \count($questions),
                \implode("\n", $questions),
                SafeToKeepBetweenRequests::class,
                NotSafeToKeepBetweenRequests::class,
            ));
        }

        if ($offences === []) {
            return;
        }

        throw new ServiceKeepsUnsafeState(\sprintf(
            "%d class(es) keep mutable state that would outlive their request under worker "
            . "mode:\n\n%s\n\nMake the class readonly, or implement %s on a shared service tagged "
            . 'kernel.reset, as autoconfigure tags it; neither helps a static property of a class '
            . 'the kernel does not reset. If any following request can safely reuse what is kept, '
            . 'mark the property or the class #[%s]. For code you cannot change, add an exclude '
            . 'rule under ajajaj_state_guard (docs/worker-state-guard.md).',
            \count($offences),
            \implode("\n", $offences),
            ResetInterface::class,
            SafeToKeepBetweenRequests::class,
        ));
    }

    /**
     * @param \ReflectionClass<object> $reflection
     *
     * @return array<string, string> keyed by class, so one that many services share is asked once
     */
    private function unansweredIn(StateGuardRules $rules, \ReflectionClass $reflection): array
    {
        $questions = [];

        for ($class = $reflection; $class !== false; $class = $class->getParentClass()) {
            $safe = $rules->safeClassAwaitingAFlagFrom($class);

            if ($safe !== null) {
                $questions[$class->getName()] = \sprintf('  %s extends %s', $class->getName(), $safe->getName());
            }
        }

        return $questions;
    }

    /**
     * @param \ReflectionClass<object> $reflection
     */
    private function offenceIn(
        ContainerBuilder $container,
        StateGuardRules $rules,
        string $serviceId,
        Definition $definition,
        \ReflectionClass $reflection,
    ): ?string {
        if ($reflection->isReadOnly()) {
            return null;
        }

        $mutable = $this->mutablePropertiesOf($reflection, $rules);

        if ($mutable === []) {
            return null;
        }

        // Autowiring registers every class under the PSR-4 root, entities and DTOs included.
        // Their fields are not worker state, so instance properties count only where
        // something actually resolves this id.
        $keepsInstance = $definition->isShared() && $this->isReachable($container, $serviceId);

        // The kernel resets only an instance it keeps, and only if a tag tells it to.
        if (
            $keepsInstance
            && $reflection->implementsInterface(ResetInterface::class)
            && $this->isTaggedForReset($container, $serviceId)
        ) {
            return null;
        }

        if (!$keepsInstance) {
            $mutable = \array_filter($mutable, static fn(\ReflectionProperty $property): bool => $property->isStatic());
        }

        if ($mutable === []) {
            return null;
        }

        $names = \array_map(fn(\ReflectionProperty $property): string => $this->nameOf($property, $reflection), $mutable);

        return \sprintf('  %s (%s): %s', $serviceId, $definition->getClass(), \implode(', ', $names));
    }

    /**
     * Decorating a service by its id moves its tags to the decorator, which Symfony records as
     * `container.decorator`, and decorating that one takes them further. The kernel resets the
     * one left holding them, so each decorator from there down has to pass `reset()` on.
     */
    private function isTaggedForReset(ContainerBuilder $container, string $serviceId): bool
    {
        for ($holder = $serviceId; $holder !== null; $holder = $this->decoratorGivenTheTagsOf($container, $holder)) {
            $definition = $container->getDefinition($holder);

            if ($definition->hasTag('kernel.reset')) {
                // The kernel resets only an instance it keeps.
                return $definition->isShared();
            }
        }

        return false;
    }

    private function decoratorGivenTheTagsOf(ContainerBuilder $container, string $serviceId): ?string
    {
        foreach ($container->getDefinitions() as $id => $definition) {
            if (($definition->getTag('container.decorator')[0]['inner'] ?? null) === $serviceId) {
                return $id;
            }
        }

        return null;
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
     * State a library class declares is left out by default, because it is not ours to fix.
     * A Doctrine fixture inherits `$referenceRepository` from `AbstractFixture`, and no
     * amount of readonly or reset on our subclass changes that — demanding it would leave a
     * downstream shop unable to build with an ordinary vendor base class.
     *
     * @param \ReflectionClass<object> $reflection
     *
     * @return list<\ReflectionProperty>
     */
    private function mutablePropertiesOf(\ReflectionClass $reflection, StateGuardRules $rules): array
    {
        $mutable = [];

        foreach ($this->propertiesOf($reflection) as $property) {
            if ($property->isReadOnly() || $property->getAttributes(SafeToKeepBetweenRequests::class) !== []) {
                continue;
            }

            if (!$rules->keptByAFlag($reflection, $property) && $rules->covers($reflection, $property)) {
                $mutable[] = $property;
            }
        }

        return $mutable;
    }

    /**
     * `getProperties()` leaves out a parent's private properties, so each parent is asked
     * for its own.
     *
     * @param \ReflectionClass<object> $reflection
     *
     * @return list<\ReflectionProperty>
     */
    private function propertiesOf(\ReflectionClass $reflection): array
    {
        $properties = $reflection->getProperties();

        for ($parent = $reflection->getParentClass(); $parent !== false; $parent = $parent->getParentClass()) {
            $properties = [...$properties, ...$parent->getProperties(\ReflectionProperty::IS_PRIVATE)];
        }

        return $properties;
    }

    /**
     * @param \ReflectionClass<object> $reflection
     */
    private function nameOf(\ReflectionProperty $property, \ReflectionClass $reflection): string
    {
        $declaredBy = $property->getDeclaringClass()->getName();
        $name = ($property->isStatic() ? 'static ' : '') . $property->getName();

        return $declaredBy === $reflection->getName() ? $name : $name . ' (from ' . $declaredBy . ')';
    }
}
