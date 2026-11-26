<?php

declare(strict_types=1);

namespace Ajajaj\Ordering;

/**
 * Turns relative constraints into one definite order, or refuses.
 *
 * The whole point of docs/listener-ordering.md: a member says "after price_resolution", not
 * "priority 15". Numeric priority forces every author to guess a number against members they
 * cannot see, and the guess silently stops working when someone else picks a closer one.
 *
 * Two properties this must have, and both are tested:
 *
 *  - a cycle is a *fatal* error naming the members involved, never a silent
 *    fallback-to-declaration-order — something ordering itself into a loop must fail at
 *    compile time, when a developer is looking, not serve subtly wrong pages;
 *  - equally-constrained members keep their declaration order, so the result is stable across
 *    runs. An unstable sort would make a deterministic pipeline produce different output for
 *    the same input, which defeats the cacheability guarantee.
 *
 * The vocabulary is deliberately generic. It began as the pipeline's own resolver and now
 * also orders service decorators, whose failure mode is worse: a decorator ordered wrongly
 * can silently discard another's work, because each rebuilds and returns the object it was
 * handed.
 */
readonly class RelativeOrderResolver
{
    public function __construct(
        private UnknownTargetPolicy $unknownTargetPolicy,
        /**
         * What the members are, in the message a failure prints — "Pipeline hooks", "Decorators
         * of api_platform.openapi.factory". A resolver shared by two mechanisms cannot name one
         * of them in its errors, and "members are ordered in a cycle" tells a reader nothing
         * about where to look.
         */
        private string $subject,
    ) {}

    /**
     * @param list<RelativelyOrdered> $members
     *
     * @return list<RelativelyOrdered>
     */
    public function order(array $members): array
    {
        $byName = [];

        foreach ($members as $member) {
            $name = $member->name();

            if (isset($byName[$name])) {
                throw new \LogicException(\sprintf(
                    '%s: two are both named "%s" (%s and %s). Names order the graph, so they must be unique.',
                    $this->subject,
                    $name,
                    $byName[$name]->describe(),
                    $member->describe(),
                ));
            }

            $byName[$name] = $member;
        }

        // Adjacency as "who must run before me", so the emitted order is dependencies-first.
        $prerequisites = \array_fill_keys(\array_keys($byName), []);

        foreach ($byName as $name => $member) {
            foreach ($member->after() as $earlier) {
                if ($this->targetExists($byName, $earlier, $member, 'after')) {
                    $prerequisites[$name][] = $earlier;
                }
            }

            foreach ($member->before() as $later) {
                if ($this->targetExists($byName, $later, $member, 'before')) {
                    $prerequisites[$later][] = $name;
                }
            }
        }

        $ordered = [];
        $state = [];

        // Iterating $byName (declaration order) rather than a queue is what makes the sort
        // stable: unconstrained members are visited, and therefore emitted, as declared.
        foreach (\array_keys($byName) as $name) {
            $this->visit($name, $prerequisites, $byName, $state, $ordered);
        }

        return $ordered;
    }

    /**
     * @param array<string, RelativelyOrdered> $byName
     */
    private function targetExists(
        array $byName,
        string $target,
        RelativelyOrdered $member,
        string $constraint,
    ): bool {
        if (isset($byName[$target])) {
            return true;
        }

        if ($this->unknownTargetPolicy === UnknownTargetPolicy::Ignore) {
            return false;
        }

        throw new \LogicException(\sprintf(
            '%s: %s declares "%s: %s", and nothing is named "%s". Known names: %s.',
            $this->subject,
            $member->describe(),
            $constraint,
            $target,
            $target,
            \implode(', ', \array_keys($byName)),
        ));
    }

    /**
     * @param array<string, list<string>>      $prerequisites
     * @param array<string, RelativelyOrdered> $byName
     * @param array<string, string>            $state
     * @param list<RelativelyOrdered>          $ordered
     * @param list<string>                     $path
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
            // $name is in $path: 'visiting' is set on entry and cleared on exit, so a name in
            // that state is one this recursion is still inside.
            $cycleStart = \array_search($name, $path, strict: true);
            \assert(\is_int($cycleStart));

            $cycle = \array_slice($path, $cycleStart);
            $cycle[] = $name;

            throw new \LogicException(\sprintf(
                '%s: ordered in a cycle: %s. Relative ordering cannot be satisfied; remove one '
                . 'of the constraints.',
                $this->subject,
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
