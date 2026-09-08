<?php

declare(strict_types=1);

namespace Ajajaj\Worker;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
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

        if ($class === null || !\str_starts_with($class, 'Ajajaj\\') || !\class_exists($class)) {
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

        $reflection = new \ReflectionClass($class);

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
     * dotted id — which is exactly how every service in this project is wired.
     */
    private function isReachable(ContainerBuilder $container, string $serviceId): bool
    {
        if ($container->getDefinition($serviceId)->isPublic()) {
            return true;
        }

        foreach ($container->getAliases() as $alias) {
            if ((string) $alias === $serviceId) {
                return true;
            }
        }

        foreach ($container->getDefinitions() as $definition) {
            foreach ($this->referencedIdsOf($definition) as $referenced) {
                if ($referenced === $serviceId) {
                    return true;
                }
            }
        }

        return false;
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

        $ids = [];

        \array_walk_recursive($arguments, static function (mixed $argument) use (&$ids): void {
            if ($argument instanceof \Symfony\Component\DependencyInjection\Reference) {
                $ids[] = (string) $argument;
            }
        });

        return $ids;
    }

    /**
     * Only properties the class declares itself. An inherited one is the parent's problem
     * and would otherwise be reported once per subclass, sending the reader to the wrong
     * file.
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

            if ($property->getDeclaringClass()->getName() !== $reflection->getName()) {
                continue;
            }

            $mutable[] = $property->getName();
        }

        return $mutable;
    }
}
