<?php

declare(strict_types=1);

namespace Ajajaj\Ordering;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Lets event listeners order themselves by name, and writes the priorities Symfony wants.
 *
 * The same trade the pipeline and service decoration already make: relative in, definite
 * order out. Symfony's dispatcher keeps its integers and its sort; what goes away is a human
 * choosing the integers. The listener this replaced said `priority: 16` with a comment
 * reading "ahead of the renderer" — the intent in prose, the number in code, and nothing
 * tying them together. Give the renderer any positive priority for an unrelated reason and
 * the order inverts with no test failing and nothing to grep for.
 *
 * Listeners differ from decorators in one way that shapes this whole pass: **ours are
 * interleaved with the framework's on a scale we do not own.** A decorator chain contains
 * only decorators, so relative ordering can describe all of it; `kernel.request` contains
 * eight Symfony listeners around one of ours. That is what ListenerAnchor exists for — a
 * vendor listener gets a name and a known priority, so `after: router` is a checkable
 * statement rather than an unwritable one.
 *
 * A tag rather than a PHP attribute, matching OrderedDecoratorPass: which event a service
 * listens on is already declared in YAML, so the position belongs in the same block.
 */
class OrderedListenerPass implements CompilerPassInterface
{
    public const string TAG = 'ajajaj.ordering.listener';

    /**
     * The gap between emitted priorities, leaving room to slot something in by hand without
     * renumbering — the renumbering exercise this mechanism exists to end.
     */
    private const int STEP = 2;

    public function process(ContainerBuilder $container): void
    {
        $byEvent = [];

        // $throwOnAbstract, so an abstract definition carrying the tag is refused here by name
        // rather than reaching RegisterListenersPass as a service the dispatcher cannot build —
        // a failure that reads as a dispatcher problem and points nowhere near the tag.
        foreach ($container->findTaggedServiceIds(self::TAG, throwOnAbstract: true) as $serviceId => $tags) {
            foreach ($tags as $tag) {
                $listener = $this->declarationOf($serviceId, $tag);

                // Two tags naming one listener on one event would reach the resolver as a
                // duplicate name and be refused there — correctly, but in a message naming the
                // same service twice, since a name is all the resolver knows a member by.
                foreach ($byEvent[$listener->event] ?? [] as $declared) {
                    if ($declared->serviceId === $serviceId && $declared->name() === $listener->name()) {
                        throw new \LogicException(\sprintf(
                            'The service "%s" declares the name "%s" twice on "%s". A listener '
                            . 'holds one position per event, so the second could only overwrite '
                            . 'the first.',
                            $serviceId,
                            $listener->name(),
                            $listener->event,
                        ));
                    }
                }

                $byEvent[$listener->event][] = $listener;
            }
        }

        foreach ($byEvent as $event => $listeners) {
            $this->applyOrder($container, $event, $listeners);
        }
    }

    /**
     * @param list<OrderedListener> $listeners
     */
    private function applyOrder(ContainerBuilder $container, string $event, array $listeners): void
    {
        $resolver = new RelativeOrderResolver(
            // Every listener we order is compiled into one container, so a name nothing
            // declares is a typo rather than an uninstalled plugin — the same reasoning as
            // decoration, and the opposite of the pipeline's.
            UnknownTargetPolicy::Refuse,
            \sprintf('Listeners on "%s"', $event),
        );

        // Anchors are stripped before resolving: they name listeners that are not in this
        // graph — we do not own them and cannot move them — so they bound the numbers rather
        // than taking a place in the sequence. Left in, every one would be refused as an
        // unknown target.
        $ordered = $resolver->order(\array_map(
            static fn(OrderedListener $listener): OrderedListener => $listener->withoutAnchors(),
            $listeners,
        ));

        $priority = $this->headPriorityFor($event, $listeners, \count($ordered));

        foreach ($ordered as $listener) {
            \assert($listener instanceof OrderedListener);

            $tag = ['event' => $event, 'priority' => $priority];

            if ($listener->method !== null) {
                $tag['method'] = $listener->method;
            }

            $container->getDefinition($listener->serviceId)->addTag('kernel.event_listener', $tag);

            $priority -= self::STEP;
        }
    }

    /**
     * The priority the first-running listener takes, from which the block descends.
     *
     * Anchors bound the block from either side, and neither side is harder than the other —
     * one bound leaves the opposite direction open, so the block can be any size. Only a
     * *two-sided* constraint has finite room, and then only because the two vendor listeners
     * are adjacent integers apart.
     *
     *  - `after: X` puts a ceiling under X, and the block descends from just below it. It must
     *    descend rather than build upwards from its tail, or growing the block pushes its head
     *    through the very listener every member declared it runs after — at two members the
     *    head ties X's own priority, and Symfony breaks a tie by registration order, so the
     *    symptom is nondeterminism rather than a visibly wrong order.
     *  - `before: Y` puts a floor above Y, and the head sits high enough that the *last*
     *    member still clears it.
     *  - Neither: the tail lands on 0, where an undeclared listener would have sat. Starting
     *    from the head instead pushes the block below every vendor listener that also
     *    defaulted; an earlier revision did that and moved Symfony's own exception logger
     *    ahead of both of ours.
     *
     * @param list<OrderedListener> $listeners
     */
    private function headPriorityFor(string $event, array $listeners, int $count): int
    {
        $ceiling = $this->boundFrom($event, $listeners, 'after');
        $floor = $this->boundFrom($event, $listeners, 'before');

        // Distance from the tail to the head, which is what both bounds have to accommodate.
        $span = ($count - 1) * self::STEP;

        // Above the floor by a full step, so the lowest-ranked member still outranks it.
        $lowestHead = $floor === null ? null : $floor + self::STEP + $span;

        // Below the ceiling by a full step, so the highest-ranked member sits under it.
        $highestHead = $ceiling === null ? null : $ceiling - self::STEP;

        // Two anchors that cross leave no room at any size, so it is not a crowding problem and
        // must not be reported as one: "order some against each other" and "anchor them to a
        // wider pair" are both useless advice for a pair that contradicts itself, and would send
        // the reader looking for a block that is too big when a single listener fails just as
        // hard.
        if ($floor !== null && $ceiling !== null && $floor >= $ceiling) {
            throw new \LogicException(\sprintf(
                'Listeners on "%s" are ordered after a listener at priority %d and before one at '
                . 'priority %d, which cannot both hold — the first runs later than the second. '
                . 'One of the two anchors is the wrong way round.',
                $event,
                $floor,
                $ceiling,
            ));
        }

        if ($lowestHead !== null && $highestHead !== null && $lowestHead > $highestHead) {
            throw new \LogicException(\sprintf(
                'Listeners on "%s" are anchored between priority %d and %d, which leaves room '
                . 'for fewer than the %d declared there. Order some of them against each other '
                . 'rather than against both anchors, or anchor them to a wider pair.',
                $event,
                $floor,
                $ceiling,
                $count,
            ));
        }

        // A ceiling wins where both apply, because it is the bound that fails silently: too low
        // and the block merely sits further down among listeners that do not care, while too
        // high puts it through the listener it declared it runs after.
        return $highestHead ?? $lowestHead ?? $span;
    }

    /**
     * The tightest anchor priority constraining this block from one side, or null if none does.
     *
     * `after` anchors give a ceiling and take the lowest, `before` anchors give a floor and
     * take the highest — in both cases the bound that satisfies every one of them.
     *
     * @param list<OrderedListener> $listeners
     */
    private function boundFrom(string $event, array $listeners, string $constraint): ?int
    {
        $bound = null;

        foreach ($listeners as $listener) {
            $targets = $constraint === 'after' ? $listener->after() : $listener->before();

            foreach ($targets as $target) {
                $anchor = ListenerAnchor::tryFrom($target);

                if ($anchor === null) {
                    continue;
                }

                if ($anchor->event() !== $event) {
                    throw new \LogicException(\sprintf(
                        'The service "%s" listens on "%s" but is ordered %s the "%s" anchor, '
                        . 'which names a listener on "%s". A listener can only be ordered '
                        . 'against something that runs on the same event.',
                        $listener->serviceId,
                        $event,
                        $constraint,
                        $anchor->value,
                        $anchor->event(),
                    ));
                }

                $bound = match (true) {
                    $bound === null => $anchor->priority(),
                    $constraint === 'after' => \min($bound, $anchor->priority()),
                    default => \max($bound, $anchor->priority()),
                };
            }
        }

        return $bound;
    }

    /**
     * @param array<mixed, mixed> $tag
     */
    private function declarationOf(string $serviceId, array $tag): OrderedListener
    {
        // `listener` rather than `name`, which Symfony's YAML loader consumes as the tag's own
        // name before this pass ever sees the attributes.
        $name = $tag['listener'] ?? null;

        if (!\is_string($name) || $name === '') {
            throw new \LogicException(\sprintf(
                'The service "%s" carries the "%s" tag without a "listener" attribute. That is '
                . 'the stable name others order themselves against, and it is deliberately not '
                . 'the service id — an id may be re-pointed, while the name is the contract.',
                $serviceId,
                self::TAG,
            ));
        }

        if (ListenerAnchor::tryFrom($name) !== null) {
            throw new \LogicException(\sprintf(
                'The service "%s" is named "%s", which is already an anchor for a listener this '
                . 'project does not own. Ordering against that name would then mean two things.',
                $serviceId,
                $name,
            ));
        }

        $event = $tag['event'] ?? null;

        if (!\is_string($event) || $event === '') {
            throw new \LogicException(\sprintf(
                'The service "%s" carries the "%s" tag without an "event" attribute. Listeners '
                . 'are ordered per event, so which one it listens on is what decides the graph '
                . 'it belongs to.',
                $serviceId,
                self::TAG,
            ));
        }

        $method = $tag['method'] ?? null;

        if ($method !== null && (!\is_string($method) || $method === '')) {
            throw new \LogicException(\sprintf(
                'The service "%s" declares a non-name (%s) as "method" on its "%s" tag.',
                $serviceId,
                \get_debug_type($method),
                self::TAG,
            ));
        }

        // A hand-written priority is refused *here*, not ignored. Symfony would accept the
        // attribute on a kernel.event_listener tag, so a developer writing both would get a
        // number that this pass then overwrites — the declared position winning silently over
        // the written one, which is worse than either alone.
        if (\array_key_exists('priority', $tag)) {
            throw new \LogicException(\sprintf(
                'The service "%s" declares both a position on its "%s" tag and a priority. This '
                . 'pass emits the priority, so the two cannot both hold. Order it against a name '
                . '— or, if it genuinely must sit at a fixed number, drop this tag and use a '
                . 'plain kernel.event_listener tag with that priority.',
                $serviceId,
                self::TAG,
            ));
        }

        return new OrderedListener(
            $serviceId,
            $event,
            $method,
            $name,
            $this->namesIn($serviceId, $tag, 'after'),
            $this->namesIn($serviceId, $tag, 'before'),
        );
    }

    /**
     * @param array<mixed, mixed> $tag
     *
     * @return list<string>
     */
    private function namesIn(string $serviceId, array $tag, string $attribute): array
    {
        $declared = $tag[$attribute] ?? [];

        // One name is written unwrapped, as it reads better and is the common case.
        if (\is_string($declared)) {
            $declared = [$declared];
        }

        if (!\is_array($declared)) {
            throw new \LogicException(\sprintf(
                'The service "%s" declares "%s" on its "%s" tag as %s. It has to be a name or a '
                . 'list of names.',
                $serviceId,
                $attribute,
                self::TAG,
                \get_debug_type($declared),
            ));
        }

        $names = [];

        foreach ($declared as $name) {
            if (!\is_string($name) || $name === '') {
                throw new \LogicException(\sprintf(
                    'The service "%s" declares a non-name (%s) in "%s" on its "%s" tag.',
                    $serviceId,
                    \get_debug_type($name),
                    $attribute,
                    self::TAG,
                ));
            }

            $names[] = $name;
        }

        return $names;
    }
}
