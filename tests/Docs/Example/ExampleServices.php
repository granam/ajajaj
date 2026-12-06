<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Docs\Example;

use Ajajaj\Ordering\OrderedDecoratorPass;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;

/**
 * Loads an example's services.yaml beside stand-ins for the core services it names, so the
 * configuration a guide shows is the configuration a test compiled.
 */
class ExampleServices
{
    /**
     * @param array<string, Definition> $core
     */
    public static function load(string $file, array $core = []): ContainerBuilder
    {
        $container = new ContainerBuilder();

        foreach ($core as $serviceId => $definition) {
            $container->setDefinition($serviceId, $definition->setPublic(true));
        }

        new YamlFileLoader($container, new FileLocator(\dirname($file)))->load(\basename($file));
        $container->addCompilerPass(new OrderedDecoratorPass());

        return $container;
    }

    /**
     * phpstan-symfony checks a literal id against the application's container, where these do not exist.
     */
    public static function service(ContainerBuilder $container, string $serviceId): ?object
    {
        return $container->get($serviceId);
    }
}
