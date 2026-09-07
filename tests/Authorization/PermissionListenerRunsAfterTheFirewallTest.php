<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Authorization;

use Ajajaj\Api\ContentNegotiationListener;
use Ajajaj\Authorization\PermissionListener;
use Ajajaj\Ordering\ListenerAnchor;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The one hand-written listener priority in this project, and what keeps it honest.
 *
 * `PermissionListener` asks who is making the request, and the token storage is empty until
 * the firewall has authenticated it — so a priority above the firewall's makes every
 * authenticated write answer 401, silently and everywhere at once. That constraint lives in a
 * number, and a number in our config is a claim about someone else's that nothing checks.
 *
 * It is not written as an `ajajaj.ordered_listener` position, which is how every other
 * listener here states its order, because OrderedListenerPass emits **one contiguous block per
 * event**: anchoring this below the firewall would drag `ContentNegotiationListener` down with
 * it, from 30 to under 8. The two want opposite sides of the same anchor, which one block
 * cannot express — so the number stays, and this test is what the mechanism would otherwise
 * have provided.
 */
final class PermissionListenerRunsAfterTheFirewallTest extends KernelTestCase
{
    #[Test]
    public function authorization_runs_below_the_firewall_that_authenticates_it(): void
    {
        $firewall = ListenerAnchor::Firewall->priority();

        self::assertLessThan(
            $firewall,
            $this->priorityOf(PermissionListener::class),
            \sprintf(
                'PermissionListener must run after the firewall (priority %d). Above it the '
                . 'token storage is still empty, so every authenticated request looks anonymous '
                . 'and every write is refused.',
                $firewall,
            ),
        );
    }

    /**
     * The other side of the same number, and the reason it cannot simply be lowered.
     *
     * Content negotiation refuses a version or a media type this API cannot serve, which is
     * true whoever is asking — so it belongs above the firewall, where it answers without
     * regard to credentials. Pinning both bounds is what makes the gap between them a
     * decision rather than a coincidence.
     */
    #[Test]
    public function negotiation_stays_above_the_firewall_so_it_answers_without_credentials(): void
    {
        self::assertGreaterThan(
            ListenerAnchor::Firewall->priority(),
            $this->priorityOf(ContentNegotiationListener::class),
            'Content negotiation must not depend on who is asking: an unserveable version is '
            . 'unserveable anonymously, and answering 401 first would make the refusal depend '
            . 'on credentials the client does not need to be told about.',
        );
    }

    private function priorityOf(string $listenerClass): int
    {
        self::bootKernel();

        $dispatcher = self::getContainer()->get('event_dispatcher');

        foreach ($dispatcher->getListeners('kernel.request') as $listener) {
            if (!\is_array($listener) || !\is_object($listener[0]) || !\is_string($listener[1])) {
                continue;
            }

            if (!$listener[0] instanceof $listenerClass) {
                continue;
            }

            $priority = $dispatcher->getListenerPriority('kernel.request', $listener);
            \assert(\is_int($priority));

            return $priority;
        }

        self::fail(\sprintf('%s is not registered on kernel.request at all.', $listenerClass));
    }
}
