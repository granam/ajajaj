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
final class OrderedListenerPass implements CompilerPassInterface
{
    public const string TAG = 'ajajaj.ordered_listener';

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
            UnknownTarget::Refuse,
            \sprintf('Listeners on "%s"', $event),
        );

        // Anchors are stripped before resolving: they name listeners that are not in this
        // graph — we do not own them and cannot move them — so they are a *ceiling* on the
        // numbers, handled below, not a member the sort could place. Left in, every one would
        // be refused as an unknown target.
        $ordered = $resolver->order(\array_map(
            static fn(OrderedListener $listener): OrderedListener => $listener->withoutAnchors(),
            $listeners,
        ));

        // Highest priority runs first, so the head of the resolved list — which runs first —
        // takes the highest number and they descend from there.
        //
        // Where the block sits depends on whether an anchor constrains it, and the two cases
        // pull in opposite directions:
        //
        //  - anchored, so the *head* starts just below the anchor and the block descends from
        //    there. Growing the block must not push its head up through the listener every
        //    member declared it runs after — which is what starting from the tail would do,
        //    silently, as soon as a second listener joined the block;
        //  - unanchored, so the *tail* lands on 0, where an undeclared listener would have sat.
        //    Starting from the head would push the block below every vendor listener that also
        //    defaulted; an earlier revision did exactly that and moved Symfony's own exception
        //    logger ahead of both of ours.
        $anchorCeiling = $this->ceilingFor($event, $listeners);

        $priority = $anchorCeiling ?? (\count($ordered) - 1) * self::STEP;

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
     * The priority the highest-ranking listener takes, when an anchor constrains the block —
     * or null when none does.
     *
     * An anchor names a vendor listener that some of ours must follow, so the whole block goes
     * underneath the lowest such anchor. Blunter than placing each listener in its own window
     * — a listener with no anchor constraint is pushed down too — and deliberately so: the
     * alternative is a partitioning that silently reorders our listeners relative to each
     * other when an anchor is added, which is the failure this pass exists to prevent. Their
     * order among themselves comes from their own constraints, and nothing here disturbs it.
     *
     * @param list<OrderedListener> $listeners
     */
    private function ceilingFor(string $event, array $listeners): ?int
    {
        $ceiling = null;

        foreach ($listeners as $listener) {
            // `before: <anchor>` is refused rather than dropped. The ceiling mechanism can only
            // push our block *below* a vendor listener, so a constraint asking to run above one
            // cannot be honoured — and silently ignoring it would leave the author believing an
            // ordering holds that nothing enforces, which is the failure this pass exists to
            // prevent. Raising ours above a vendor listener needs a floor as well as a ceiling;
            // no case in this project wants one, so it is refused rather than guessed at.
            foreach ($listener->before() as $target) {
                $anchor = ListenerAnchor::tryFrom($target);

                if ($anchor !== null) {
                    throw new \LogicException(\sprintf(
                        'The service "%s" declares "before: %s", and that anchor names a listener '
                        . 'this project does not own. Anchors can only place ours below a vendor '
                        . 'listener, not above it.',
                        $listener->serviceId,
                        $anchor->value,
                    ));
                }
            }

            foreach ($listener->after() as $target) {
                $anchor = ListenerAnchor::tryFrom($target);

                if ($anchor === null) {
                    continue;
                }

                if ($anchor->event() !== $event) {
                    throw new \LogicException(\sprintf(
                        'The service "%s" listens on "%s" but is ordered after the "%s" anchor, '
                        . 'which names a listener on "%s". A listener can only be ordered '
                        . 'against something that runs on the same event.',
                        $listener->serviceId,
                        $event,
                        $anchor->value,
                        $anchor->event(),
                    ));
                }

                $ceiling = $ceiling === null
                    ? $anchor->priority()
                    : \min($ceiling, $anchor->priority());
            }
        }

        // One step under the anchor, so every member sits below the listener it follows.
        return $ceiling === null ? null : $ceiling - self::STEP;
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
