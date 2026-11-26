<?php

declare(strict_types=1);

namespace Ajajaj\Worker;

use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * Switches the worker-state guard on and gives it the `ajajaj_state_guard` configuration. A
 * shop with a Kernel of its own gets both by listing this in `config/bundles.php`.
 */
class AjajajStateGuardBundle extends AbstractBundle
{
    public function configure(DefinitionConfigurator $definition): void
    {
        $root = $definition->rootNode();
        $root->children()
            ->append($this->rules('include', 'Brought into the guard, such as a plugin under vendor/.'))
            ->append($this->rules('exclude', 'Taken out of the guard.'));
    }

    /**
     * @param array<array-key, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        $container->setParameter(StateGuardRules::PARAMETER, $config);
    }

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        // Below 0, so that a bundle listed after this one has added its references, which
        // decide what is reachable. Above -32, where the test container references every
        // private service and so makes each entity and DTO reachable.
        $container->addCompilerPass(new StatelessResidentServicesPass(), PassConfig::TYPE_BEFORE_REMOVING, -16);
    }

    private function rules(string $side, string $info): ArrayNodeDefinition
    {
        $node = new ArrayNodeDefinition($side);
        $node->info($info)->addDefaultsIfNotSet();

        // The singular is what an XML file repeats.
        $kinds = ['directories' => 'directory', 'namespaces' => 'namespace', 'classes' => 'class', 'properties' => 'property'];

        foreach ($kinds as $plural => $singular) {
            $node->children()->arrayNode($plural, $singular)->scalarPrototype()->cannotBeEmpty();
        }

        return $node;
    }
}
