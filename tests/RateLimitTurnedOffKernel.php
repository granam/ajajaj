<?php

declare(strict_types=1);

namespace Ajajaj\Tests;

use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A deployment that turned the write rate limit off, the way docs/implementation/rate-limit.md
 * tells it to.
 */
class RateLimitTurnedOffKernel extends ReconfiguredKernel
{
    protected function reconfigure(ContainerBuilder $container): void
    {
        $container->setAlias('ajajaj.api.rate_limiter', 'ajajaj.api.unlimited_rate_limiter');
    }
}
