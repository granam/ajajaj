<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Ordering;

use Ajajaj\Ordering\OrderedListenerPass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

final class OrderedListenerPassTest extends TestCase
{
    /**
     * @param array<string, mixed> $tagAttributes
     */
    private function addListener(
        ContainerBuilder $container,
        string $serviceId,
        array $tagAttributes,
    ): Definition {
        $definition = new Definition(ListenerDouble::class);
        $definition->addTag(OrderedListenerPass::TAG, $tagAttributes);
        $container->setDefinition($serviceId, $definition);

        return $definition;
    }

    /**
     * A chain of listeners, each after the previous, all squeezed between the two kernel.request
     * anchors — the only shape with a finite budget.
     */
    private function addChainBetweenAnchors(ContainerBuilder $container, int $count): void
    {
        $previous = null;

        for ($index = 0; $index < $count; $index++) {
            $name = 'listener_' . $index;
            $after = ['router'];

            if ($previous !== null) {
                $after[] = $previous;
            }

            $this->addListener($container, $name, [
                'listener' => $name,
                'event' => 'kernel.request',
                'after' => $after,
                'before' => ['locale'],
            ]);

            $previous = $name;
        }
    }

    /**
     * @return list<array{id: string, priority: int}>
     */
    private function dispatchOrder(ContainerBuilder $container, string $event): array
    {
        $listeners = [];

        foreach ($container->findTaggedServiceIds('kernel.event_listener') as $serviceId => $tags) {
            foreach ($tags as $tag) {
                if (($tag['event'] ?? null) !== $event) {
                    continue;
                }

                $priority = $tag['priority'] ?? 0;
                \assert(\is_int($priority));

                $listeners[] = ['id' => $serviceId, 'priority' => $priority];
            }
        }

        // Highest priority first, which is the dispatcher's own order.
        \usort($listeners, static fn(array $a, array $b): int => $b['priority'] <=> $a['priority']);

        return $listeners;
    }

    /**
     * @return list<string>
     */
    private function orderedIds(ContainerBuilder $container, string $event): array
    {
        return \array_map(
            static fn(array $listener): string => $listener['id'],
            $this->dispatchOrder($container, $event),
        );
    }

    #[Test]
    public function before_puts_a_listener_ahead_of_the_one_it_names(): void
    {
        $container = new ContainerBuilder();
        $this->addListener($container, 'renderer', [
            'listener' => 'renderer',
            'event' => 'kernel.exception',
        ]);
        $this->addListener($container, 'translator', [
            'listener' => 'translator',
            'event' => 'kernel.exception',
            'before' => ['renderer'],
        ]);

        new OrderedListenerPass()->process($container);

        self::assertSame(['translator', 'renderer'], $this->orderedIds($container, 'kernel.exception'));
    }

    #[Test]
    public function after_puts_a_listener_behind_the_one_it_names(): void
    {
        $container = new ContainerBuilder();
        $this->addListener($container, 'second', [
            'listener' => 'second',
            'event' => 'kernel.exception',
            'after' => ['first'],
        ]);
        $this->addListener($container, 'first', [
            'listener' => 'first',
            'event' => 'kernel.exception',
        ]);

        new OrderedListenerPass()->process($container);

        self::assertSame(['first', 'second'], $this->orderedIds($container, 'kernel.exception'));
    }

    /**
     * Listeners are ordered per event, so a name in one event's graph is not a target in
     * another's — and each block is numbered from its own ceiling.
     */
    #[Test]
    public function listeners_on_different_events_are_ordered_independently(): void
    {
        $container = new ContainerBuilder();
        $this->addListener($container, 'on_request', [
            'listener' => 'shared_name',
            'event' => 'kernel.request',
        ]);
        $this->addListener($container, 'on_exception', [
            'listener' => 'shared_name',
            'event' => 'kernel.exception',
        ]);

        new OrderedListenerPass()->process($container);

        self::assertSame(['on_request'], $this->orderedIds($container, 'kernel.request'));
        self::assertSame(['on_exception'], $this->orderedIds($container, 'kernel.exception'));
    }

    /**
     * A block with no anchor ends at 0 — where an undeclared listener would have sat — rather
     * than below every vendor listener that also defaulted. Getting this wrong is invisible in
     * the relative order of *our* listeners and changes where the framework's fall among them:
     * an earlier revision emitted -2 and -4, silently moving Symfony's own exception logger
     * ahead of both of ours.
     */
    #[Test]
    public function an_unanchored_block_ends_at_the_default_priority(): void
    {
        $container = new ContainerBuilder();
        $this->addListener($container, 'first', [
            'listener' => 'first',
            'event' => 'kernel.exception',
            'before' => ['second'],
        ]);
        $this->addListener($container, 'second', [
            'listener' => 'second',
            'event' => 'kernel.exception',
        ]);

        new OrderedListenerPass()->process($container);

        self::assertSame(
            [['id' => 'first', 'priority' => 2], ['id' => 'second', 'priority' => 0]],
            $this->dispatchOrder($container, 'kernel.exception'),
        );
    }

    /**
     * The whole reason anchors exist: a vendor listener has no name in our vocabulary, so
     * without this the one real cross-vendor constraint in the project could not be written.
     */
    #[Test]
    public function an_anchor_puts_the_block_below_the_vendor_listener_it_names(): void
    {
        $container = new ContainerBuilder();
        $this->addListener($container, 'negotiation', [
            'listener' => 'negotiation',
            'event' => 'kernel.request',
            'after' => ['router'],
        ]);

        new OrderedListenerPass()->process($container);

        // RouterListener sits at 32; ours must land under it and above the listeners below.
        self::assertSame(
            [['id' => 'negotiation', 'priority' => 30]],
            $this->dispatchOrder($container, 'kernel.request'),
        );
    }

    /**
     * An anchor constrains the numbers, not the sequence, so it must not reach the sort — and
     * it must not be quietly dropped either, or the constraint would be believed and unmet.
     */
    #[Test]
    public function an_anchor_does_not_disturb_the_order_among_our_own_listeners(): void
    {
        $container = new ContainerBuilder();
        $this->addListener($container, 'negotiation', [
            'listener' => 'negotiation',
            'event' => 'kernel.request',
            'after' => ['router'],
            'before' => ['downstream'],
        ]);
        $this->addListener($container, 'downstream', [
            'listener' => 'downstream',
            'event' => 'kernel.request',
        ]);

        new OrderedListenerPass()->process($container);

        // Both under the router at 32, and in the order they declared between themselves.
        self::assertSame(
            [['id' => 'negotiation', 'priority' => 30], ['id' => 'downstream', 'priority' => 28]],
            $this->dispatchOrder($container, 'kernel.request'),
        );
    }

    /**
     * Every member of an anchored block stays below the anchor, however many there are.
     *
     * The head starts under the anchor and the block descends; numbering from the tail up
     * instead would push the head to the anchor's own priority with two listeners and above it
     * with three — silently breaking the very `after` each of them declared, and only once a
     * second listener joined. With one anchored listener, which is all this project has today,
     * both arrangements look identical.
     */
    #[Test]
    public function every_listener_of_an_anchored_block_stays_below_the_anchor(): void
    {
        $container = new ContainerBuilder();
        $this->addListener($container, 'first', [
            'listener' => 'first',
            'event' => 'kernel.request',
            'after' => ['router'],
            'before' => ['second'],
        ]);
        $this->addListener($container, 'second', [
            'listener' => 'second',
            'event' => 'kernel.request',
            'after' => ['router'],
            'before' => ['third'],
        ]);
        $this->addListener($container, 'third', [
            'listener' => 'third',
            'event' => 'kernel.request',
            'after' => ['router'],
        ]);

        new OrderedListenerPass()->process($container);

        $ordered = $this->dispatchOrder($container, 'kernel.request');

        self::assertSame(['first', 'second', 'third'], \array_column($ordered, 'id'));

        foreach ($ordered as $listener) {
            self::assertLessThan(
                32,
                $listener['priority'],
                \sprintf('"%s" was placed at or above the router it declared it runs after.', $listener['id']),
            );
        }
    }

    /**
     * A `before` anchor is the mirror of an `after` one and no harder: one bound leaves the
     * opposite direction open, so the block can be any size. This was refused for a while on
     * the reasoning that raising a block needed a floor *and* a ceiling — it needs only the
     * floor, exactly as lowering one needs only the ceiling.
     */
    #[Test]
    public function ordering_before_an_anchor_puts_the_block_above_it(): void
    {
        $container = new ContainerBuilder();
        $this->addListener($container, 'early', [
            'listener' => 'early',
            'event' => 'kernel.request',
            'before' => ['router'],
        ]);

        new OrderedListenerPass()->process($container);

        self::assertSame(
            [['id' => 'early', 'priority' => 34]],
            $this->dispatchOrder($container, 'kernel.request'),
        );
    }

    /**
     * The *last* member has to clear the floor, so the head rises with the block's size —
     * the mirror of an anchored block descending from its ceiling.
     */
    #[Test]
    public function every_listener_of_a_floored_block_stays_above_the_anchor(): void
    {
        $container = new ContainerBuilder();
        $this->addListener($container, 'first', [
            'listener' => 'first',
            'event' => 'kernel.request',
            'before' => ['router', 'second'],
        ]);
        $this->addListener($container, 'second', [
            'listener' => 'second',
            'event' => 'kernel.request',
            'before' => ['router', 'third'],
        ]);
        $this->addListener($container, 'third', [
            'listener' => 'third',
            'event' => 'kernel.request',
            'before' => ['router'],
        ]);

        new OrderedListenerPass()->process($container);

        $ordered = $this->dispatchOrder($container, 'kernel.request');
        self::assertSame(['first', 'second', 'third'], \array_column($ordered, 'id'));

        foreach ($ordered as $listener) {
            self::assertGreaterThan(
                32,
                $listener['priority'],
                \sprintf('"%s" was placed at or below the router it declared it runs before.', $listener['id']),
            );
        }
    }

    /**
     * The only case with finite room, and the reason the pass computes both bounds rather than
     * one: a block named between two vendor listeners has exactly the integers between them.
     * Here that is 17..31, and the block takes the top of it.
     */
    #[Test]
    public function a_block_between_two_anchors_sits_between_them(): void
    {
        $container = new ContainerBuilder();
        $this->addListener($container, 'between', [
            'listener' => 'between',
            'event' => 'kernel.request',
            'after' => ['router'],
            'before' => ['locale'],
        ]);

        new OrderedListenerPass()->process($container);

        // Under the router at 32, over the locale listener at 16.
        self::assertSame(
            [['id' => 'between', 'priority' => 30]],
            $this->dispatchOrder($container, 'kernel.request'),
        );
    }

    /**
     * The accepting side of the same boundary, which is what makes the pair pin it.
     *
     * Without this, a guard tightened by one step would still pass every other test in the file:
     * the refusal below keeps refusing, and the single-listener case above sits at the top of the
     * range where nothing is tight. Seven is the most that fits between 16 and 32.
     */
    #[Test]
    public function a_block_that_exactly_fills_the_gap_between_two_anchors_is_accepted(): void
    {
        $container = new ContainerBuilder();
        $this->addChainBetweenAnchors($container, 7);

        new OrderedListenerPass()->process($container);

        $ordered = $this->dispatchOrder($container, 'kernel.request');

        self::assertCount(7, $ordered);
        self::assertSame([30, 28, 26, 24, 22, 20, 18], \array_column($ordered, 'priority'));

        foreach ($ordered as $listener) {
            self::assertGreaterThan(16, $listener['priority']);
            self::assertLessThan(32, $listener['priority']);
        }
    }

    /**
     * Two anchors that cross cannot both hold at any block size, so this is not the crowding
     * failure below and must not be reported as one — "order some against each other" and
     * "anchor them to a wider pair" are useless advice for a pair that contradicts itself.
     */
    #[Test]
    public function two_anchors_the_wrong_way_round_fail_the_build_as_a_contradiction(): void
    {
        $container = new ContainerBuilder();
        $this->addListener($container, 'impossible', [
            'listener' => 'impossible',
            'event' => 'kernel.request',
            'after' => ['locale'],
            'before' => ['router'],
        ]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/the wrong way round/');

        new OrderedListenerPass()->process($container);
    }

    /**
     * Refused rather than emitted anyway, which would silently push members through one of the
     * anchors they named. Adjacent vendor priorities are the whole budget, so this is the one
     * shape the mechanism genuinely cannot satisfy — and it takes an implausible number of
     * listeners to reach, which is why the message says how to get out of it.
     */
    #[Test]
    public function a_block_too_large_for_the_gap_between_two_anchors_fails_the_build(): void
    {
        $container = new ContainerBuilder();

        // 16 and 32 leave 15 usable integers, so 8 listeners at a step of 2 cannot fit.
        $this->addChainBetweenAnchors($container, 8);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/anchored between priority 16 and 32/');

        new OrderedListenerPass()->process($container);
    }

    #[Test]
    public function an_anchor_from_another_event_fails_the_build(): void
    {
        $container = new ContainerBuilder();
        $this->addListener($container, 'wrong_event', [
            'listener' => 'wrong_event',
            'event' => 'kernel.exception',
            'after' => ['router'],
        ]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/same event/');

        new OrderedListenerPass()->process($container);
    }

    #[Test]
    public function a_constraint_naming_no_listener_fails_the_build(): void
    {
        $container = new ContainerBuilder();
        $this->addListener($container, 'lonely', [
            'listener' => 'lonely',
            'event' => 'kernel.exception',
            'after' => ['typo'],
        ]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/nothing is named "typo"/');

        new OrderedListenerPass()->process($container);
    }

    #[Test]
    public function a_cycle_fails_the_build_naming_the_event(): void
    {
        $container = new ContainerBuilder();
        $this->addListener($container, 'a', ['listener' => 'a', 'event' => 'kernel.exception', 'after' => ['b']]);
        $this->addListener($container, 'b', ['listener' => 'b', 'event' => 'kernel.exception', 'after' => ['a']]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/cycle/');
        $this->expectExceptionMessageMatches('/kernel\.exception/');

        new OrderedListenerPass()->process($container);
    }

    /**
     * Symfony would accept a priority on the emitted tag, so a listener declaring both would
     * get a number this pass then overwrites — the declared position winning silently over the
     * written one, which is worse than either alone.
     */
    #[Test]
    public function declaring_both_a_position_and_a_priority_fails_the_build(): void
    {
        $container = new ContainerBuilder();
        $this->addListener($container, 'both', [
            'listener' => 'both',
            'event' => 'kernel.exception',
            'priority' => 16,
        ]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/cannot both hold/');

        new OrderedListenerPass()->process($container);
    }

    /**
     * A listener taking an anchor's name would make that name mean two things, and constraints
     * against it would resolve to whichever the reader had in mind.
     */
    #[Test]
    public function a_listener_named_after_an_anchor_fails_the_build(): void
    {
        $container = new ContainerBuilder();
        $this->addListener($container, 'impostor', ['listener' => 'router', 'event' => 'kernel.request']);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/already an anchor/');

        new OrderedListenerPass()->process($container);
    }

    #[Test]
    public function the_tag_without_an_event_fails_the_build(): void
    {
        $container = new ContainerBuilder();
        $this->addListener($container, 'eventless', ['listener' => 'eventless']);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/without an "event" attribute/');

        new OrderedListenerPass()->process($container);
    }

    #[Test]
    public function the_tag_without_a_listener_name_fails_the_build(): void
    {
        $container = new ContainerBuilder();
        $this->addListener($container, 'nameless', ['event' => 'kernel.exception']);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/without a "listener" attribute/');

        new OrderedListenerPass()->process($container);
    }

    /**
     * An abstract definition cannot be instantiated, so tagging one produces a listener the
     * dispatcher cannot build. Refused here, by name, rather than reaching RegisterListenersPass
     * as a failure that reads as a dispatcher problem and points nowhere near the tag.
     */
    #[Test]
    public function an_abstract_service_carrying_the_tag_fails_the_build(): void
    {
        $container = new ContainerBuilder();
        $definition = $this->addListener($container, 'abstract_one', [
            'listener' => 'abstract_one',
            'event' => 'kernel.exception',
        ]);
        $definition->setAbstract(true);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/must not be abstract/');

        new OrderedListenerPass()->process($container);
    }

    /**
     * The resolver would refuse this too, as a duplicate name — but in a message naming the same
     * service twice, since a name is all it knows a member by. Caught here so the error says
     * which service and which event.
     */
    #[Test]
    public function one_service_declaring_a_name_twice_on_an_event_fails_the_build(): void
    {
        $container = new ContainerBuilder();
        $definition = $this->addListener($container, 'twice', [
            'listener' => 'twice',
            'event' => 'kernel.exception',
        ]);
        $definition->addTag(OrderedListenerPass::TAG, [
            'listener' => 'twice',
            'event' => 'kernel.exception',
        ]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/declares the name "twice" twice/');

        new OrderedListenerPass()->process($container);
    }

    /**
     * The same service may listen twice on one event under *different* names — two methods, two
     * positions — which is a legitimate shape and must not be caught by the guard above.
     */
    #[Test]
    public function one_service_may_listen_twice_on_an_event_under_different_names(): void
    {
        $container = new ContainerBuilder();
        $definition = $this->addListener($container, 'two_hats', [
            'listener' => 'early',
            'event' => 'kernel.exception',
            'method' => 'onEarly',
            'before' => ['late'],
        ]);
        $definition->addTag(OrderedListenerPass::TAG, [
            'listener' => 'late',
            'event' => 'kernel.exception',
            'method' => 'onLate',
        ]);

        new OrderedListenerPass()->process($container);

        $tags = $container->getDefinition('two_hats')->getTag('kernel.event_listener');
        self::assertSame(
            [['event' => 'kernel.exception', 'priority' => 2, 'method' => 'onEarly'],
                ['event' => 'kernel.exception', 'priority' => 0, 'method' => 'onLate']],
            $tags,
        );
    }

    /**
     * A listener whose callable is not __invoke keeps its method, or the emitted tag would
     * point the dispatcher at a method that does not exist.
     */
    #[Test]
    public function a_declared_method_reaches_the_emitted_tag(): void
    {
        $container = new ContainerBuilder();
        $this->addListener($container, 'with_method', [
            'listener' => 'with_method',
            'event' => 'kernel.exception',
            'method' => 'onKernelException',
        ]);

        new OrderedListenerPass()->process($container);

        $tags = $container->getDefinition('with_method')->getTag('kernel.event_listener');
        self::assertSame('onKernelException', $tags[0]['method'] ?? null);
    }
}

class ListenerDouble
{
    public function __invoke(): void {}
}
