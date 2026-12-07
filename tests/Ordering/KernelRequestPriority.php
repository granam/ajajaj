<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Ordering;

use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Where a listener really sits on `kernel.request`, asked of the compiled dispatcher, for the
 * listeners whose priority is written by hand.
 */
readonly class KernelRequestPriority
{
    public static function of(EventDispatcherInterface $dispatcher, string $listenerClass): ?int
    {
        foreach ($dispatcher->getListeners('kernel.request') as $listener) {
            if (!\is_array($listener) || !($listener[0] instanceof $listenerClass) || !\is_callable($listener)) {
                continue;
            }

            return $dispatcher->getListenerPriority('kernel.request', $listener);
        }

        return null;
    }
}
