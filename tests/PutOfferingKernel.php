<?php

declare(strict_types=1);

namespace Ajajaj\Tests;

use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A deployment that turned PUT on, over the default in config/packages/put.yaml.
 */
class PutOfferingKernel extends ReconfiguredKernel
{
    protected function reconfigure(ContainerBuilder $container): void
    {
        $container->setParameter('ajajaj.api.offers_put', true);
    }
}
