<?php

declare(strict_types=1);

namespace Ajajaj\Tests;

use Ajajaj\Kernel;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The test kernel of a deployment that turned PUT on, so both states of the switch are tested.
 *
 * Its own cache and build directories, because the route collection and the API metadata are
 * compiled: sharing the default kernel's would serve one state's routes to the other's tests.
 */
class PutOfferingKernel extends Kernel
{
    private const string DIRECTORY_SUFFIX = '_offering_put';

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        parent::registerContainerConfiguration($loader);

        // Loaded last, so it wins over the default in config/packages/put.yaml, as a shop's
        // own configuration would.
        $loader->load(static function (ContainerBuilder $container): void {
            $container->setParameter('ajajaj.api.offers_put', true);
        });
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . self::DIRECTORY_SUFFIX;
    }

    public function getBuildDir(): string
    {
        $buildDir = parent::getBuildDir();

        return \str_ends_with($buildDir, self::DIRECTORY_SUFFIX) ? $buildDir : $buildDir . self::DIRECTORY_SUFFIX;
    }
}
