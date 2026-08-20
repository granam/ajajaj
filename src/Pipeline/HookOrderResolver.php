<?php

declare(strict_types=1);

namespace Ajajaj\Pipeline;

/**
 * Turns relative constraints into one definite order, or refuses.
 *
 * The whole point of docs/listener-ordering.md: a hook says "after price_resolution", not
 * "priority 15". Numeric priority forces every author to guess a number against listeners
 * they cannot see, and the guess silently stops working when someone else picks a closer
 * one.
 *
 * Two properties this must have, and both are tested:
 *
 *  - a cycle is a *fatal* error naming the hooks involved, never a silent
 *    fallback-to-declaration-order — a plugin ordering itself into a loop must fail at
 *    compile time, when a developer is looking, not serve subtly wrong pages;
 *  - equally-constrained hooks keep their declaration order, so the result is stable
 *    across runs. An unstable sort would make a deterministic pipeline produce different
 *    output for the same input, which defeats the cacheability guarantee.
 */
final class HookOrderResolver
{
    /**
     * @param list<PipelineHook> $hooks
     *
     * @return list<PipelineHook>
     */
    public function order(array $hooks): array
    {
        $byName = [];

        foreach ($hooks as $hook) {
            $name = $hook->name();

            if (isset($byName[$name])) {
                throw new \LogicException(\sprintf(
                    'Two hooks are both named "%s" (%s and %s). Names order the graph, so they must be unique.',
                    $name,
                    $byName[$name]::class,
                    $hook::class,
                ));
            }

            $byName[$name] = $hook;
        }

        // Adjacency as "who must run before me", so the emitted order is dependencies-first.
        // Constraints naming an absent hook are dropped: a hook ordered against a plugin
        // that is not installed is a normal, valid configuration.
        $prerequisites = \array_fill_keys(\array_keys($byName), []);

        foreach ($byName as $name => $hook) {
            foreach ($hook->after() as $earlier) {
                if (isset($byName[$earlier])) {
                    $prerequisites[$name][] = $earlier;
                }
            }

            foreach ($hook->before() as $later) {
                if (isset($byName[$later])) {
                    $prerequisites[$later][] = $name;
                }
            }
        }

        $ordered = [];
        $state = [];

        // Iterating $byName (declaration order) rather than a queue is what makes the sort
        // stable: unconstrained hooks are visited, and therefore emitted, as declared.
        foreach ($byName as $name => $hook) {
            $this->visit($name, $prerequisites, $byName, $state, $ordered);
        }

        return $ordered;
    }

    /**
     * @param array<string, list<string>>  $prerequisites
     * @param array<string, PipelineHook>  $byName
     * @param array<string, string>        $state
     * @param list<PipelineHook>           $ordered
     * @param list<string>                 $path
     */
    private function visit(
        string $name,
        array $prerequisites,
        array $byName,
        array &$state,
        array &$ordered,
        array $path = [],
    ): void {
        if (($state[$name] ?? null) === 'done') {
            return;
        }

        if (($state[$name] ?? null) === 'visiting') {
            // $name is in $path: 'visiting' is set on entry and cleared on exit, so a
            // name in that state is one this recursion is still inside.
            $cycleStart = \array_search($name, $path, strict: true);
            \assert(\is_int($cycleStart));

            $cycle = \array_slice($path, $cycleStart);
            $cycle[] = $name;

            throw new \LogicException(\sprintf(
                'Pipeline hooks are ordered in a cycle: %s. Relative ordering cannot be satisfied; '
                . 'remove one of the constraints.',
                \implode(' → ', $cycle),
            ));
        }

        $state[$name] = 'visiting';
        $path[] = $name;

        foreach ($prerequisites[$name] as $earlier) {
            $this->visit($earlier, $prerequisites, $byName, $state, $ordered, $path);
        }

        $state[$name] = 'done';
        $ordered[] = $byName[$name];
    }
}
