<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Ordering;

use Ajajaj\Ordering\ListenerAnchor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What makes an anchor safe rather than a second hard-coded number.
 *
 * An anchor states that a listener we do not own sits at a given priority, and our own
 * listeners are then placed relative to it. That claim is about *someone else's* config, so
 * it can stop being true without anything here changing — a Symfony upgrade moving
 * RouterListener would silently reorder ours around it, which is exactly the class of
 * failure relative ordering exists to end.
 *
 * So every anchor is asserted against the running dispatcher. A framework upgrade that moves
 * one fails here, naming it, instead of being discovered from a wrong response much later.
 */
final class ListenerAnchorsMatchDispatcherTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{ListenerAnchor}>
     */
    public static function anchors(): iterable
    {
        foreach (ListenerAnchor::cases() as $anchor) {
            yield $anchor->value => [$anchor];
        }
    }

    #[Test]
    #[DataProvider('anchors')]
    public function the_anchor_names_a_listener_the_dispatcher_actually_has(ListenerAnchor $anchor): void
    {
        self::assertNotNull(
            $this->priorityOf($anchor),
            \sprintf(
                'The "%s" anchor names %s on "%s", and the dispatcher has no such listener. '
                . 'Anchors exist so our listeners can be ordered against the framework\'s; one '
                . 'naming a listener that is gone orders them against nothing.',
                $anchor->value,
                $anchor->callable(),
                $anchor->event(),
            ),
        );
    }

    #[Test]
    #[DataProvider('anchors')]
    public function the_anchor_states_the_priority_the_dispatcher_uses(ListenerAnchor $anchor): void
    {
        self::assertSame(
            $anchor->priority(),
            $this->priorityOf($anchor),
            \sprintf(
                'The "%s" anchor says %s runs at %d, and the dispatcher disagrees. Every '
                . 'listener ordered against this anchor is now placed by a number that is no '
                . 'longer true — update ListenerAnchor to match, having checked our listeners '
                . 'still belong on the same side of it.',
                $anchor->value,
                $anchor->callable(),
                $anchor->priority(),
            ),
        );
    }

    private function priorityOf(ListenerAnchor $anchor): ?int
    {
        self::bootKernel();

        $dispatcher = self::getContainer()->get('event_dispatcher');

        foreach ($dispatcher->getListeners($anchor->event()) as $listener) {
            // A listener may be a closure or an invokable object; only the [object, method]
            // form can be matched against an anchor's class and method.
            if (!\is_array($listener) || !\is_object($listener[0]) || !\is_string($listener[1])) {
                continue;
            }

            // `instanceof`, not a class-name comparison: the security bundle runs
            // TraceableFirewallListener — a subclass — whenever the profiler is on, so an
            // exact match would find the firewall in dev and test and miss it in prod, which
            // is the one build nothing else here checks.
            if (!$listener[0] instanceof ($anchor->listenerClass()) || $listener[1] !== $anchor->method()) {
                continue;
            }

            return $dispatcher->getListenerPriority($anchor->event(), $listener);
        }

        return null;
    }
}
