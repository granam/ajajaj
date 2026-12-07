<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api\RateLimit;

use Ajajaj\Api\Idempotency\IdempotencyListener;
use Ajajaj\Api\RateLimit\RateLimitListener;
use Ajajaj\Authorization\PermissionListener;
use Ajajaj\Tests\Ordering\KernelRequestPriority;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Both positions are hand-written priorities, so the dispatcher is asked rather than the config.
 */
class RateLimitRunsBetweenAuthorizationAndIdempotencyTest extends KernelTestCase
{
    #[Test]
    public function the_limiter_runs_after_authorization(): void
    {
        self::assertLessThan(
            $this->priorityOf(PermissionListener::class),
            $this->priorityOf(RateLimitListener::class),
            'The limiter keys on the viewer, and a 401 or 403 must not spend the budget of the '
            . 'account it names.',
        );
    }

    #[Test]
    public function the_limiter_runs_before_idempotency(): void
    {
        self::assertGreaterThan(
            $this->priorityOf(IdempotencyListener::class),
            $this->priorityOf(RateLimitListener::class),
            'Below the idempotency listener a 429 would answer a request whose key was already '
            . 'reserved, and it would be stored and replayed for the whole retention window.',
        );
    }

    private function priorityOf(string $listenerClass): int
    {
        self::bootKernel();

        return KernelRequestPriority::of(self::getContainer()->get('event_dispatcher'), $listenerClass)
            ?? self::fail(\sprintf('%s is not registered on kernel.request at all.', $listenerClass));
    }
}
