<?php

declare(strict_types=1);

namespace Ajajaj\Tests;

use Ajajaj\Kernel;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The test kernel of a deployment that changed the shipped configuration, so both states are tested.
 *
 * Its own cache and build directories, named after the subclass, because the route collection and
 * the API metadata are cached by path: sharing the default kernel's would serve one state to the
 * other's tests.
 */
abstract class ReconfiguredKernel extends Kernel
{
    abstract protected function reconfigure(ContainerBuilder $container): void;

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        parent::registerContainerConfiguration($loader);

        // Loaded last, so it wins over config/, as a shop's own configuration would.
        $loader->load(function (ContainerBuilder $container): void {
            $this->reconfigure($container);
        });
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . $this->directorySuffix();
    }

    public function getBuildDir(): string
    {
        $buildDir = parent::getBuildDir();

        return \str_ends_with($buildDir, $this->directorySuffix()) ? $buildDir : $buildDir . $this->directorySuffix();
    }

    private function directorySuffix(): string
    {
        return '_' . \strtr(static::class, '\\', '_');
    }
}
