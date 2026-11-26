<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Worker;

use Ajajaj\Worker\AjajajStateGuardBundle;
use Ajajaj\Worker\Exceptions\ChildOfSafeClassNotFlagged;
use Ajajaj\Worker\Exceptions\ServiceKeepsUnsafeState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\FileLoader;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Loader\XmlFileLoader;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;
use Symfony\Component\DependencyInjection\ParameterBag\FrozenParameterBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

/**
 * The rules as a project writes them, read by Symfony's own loaders and compiled with the
 * bundle, so what is tested is the path from a config file to a refused build.
 */
class StateGuardConfigurationTest extends TestCase
{
    use DeclaresTemporaryClasses;

    private const string YAML = <<<'YAML'
        ajajaj_state_guard:
            include:
                namespaces: ['Symfony\Component\DependencyInjection\ParameterBag']
            exclude:
                properties: ['Symfony\Component\DependencyInjection\ParameterBag\ParameterBag::$resolved']
        YAML;

    private const string PHP_CONFIGURATOR = <<<'PHP'
        <?php

        use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

        return static function (ContainerConfigurator $container): void {
            $container->extension('ajajaj_state_guard', [
                'include' => ['namespaces' => ['Symfony\Component\DependencyInjection\ParameterBag']],
                'exclude' => ['properties' => ['Symfony\Component\DependencyInjection\ParameterBag\ParameterBag::$resolved']],
            ]);
        };
        PHP;

    private const string PHP_ARRAY = <<<'PHP'
        <?php

        namespace Symfony\Component\DependencyInjection\Loader\Configurator;

        return App::config([
            'ajajaj_state_guard' => [
                'include' => ['namespaces' => ['Symfony\Component\DependencyInjection\ParameterBag']],
                'exclude' => ['properties' => ['Symfony\Component\DependencyInjection\ParameterBag\ParameterBag::$resolved']],
            ],
        ]);
        PHP;

    private const string XML = <<<'XML'
        <?xml version="1.0" encoding="UTF-8" ?>
        <container xmlns="http://symfony.com/schema/dic/services"
            xmlns:guard="http://example.org/schema/dic/ajajaj_state_guard">
            <guard:config>
                <guard:include>
                    <guard:namespace>Symfony\Component\DependencyInjection\ParameterBag</guard:namespace>
                </guard:include>
                <guard:exclude>
                    <guard:property>Symfony\Component\DependencyInjection\ParameterBag\ParameterBag::$resolved</guard:property>
                </guard:exclude>
            </guard:config>
        </container>
        XML;

    /**
     * @return iterable<string, array{string, class-string<FileLoader>, string}>
     */
    public static function formats(): iterable
    {
        yield 'YAML' => ['guard.yaml', YamlFileLoader::class, self::YAML];
        yield 'PHP with the configurator' => ['guard.php', PhpFileLoader::class, self::PHP_CONFIGURATOR];
        yield 'PHP returning an array' => ['guard.php', PhpFileLoader::class, self::PHP_ARRAY];
    }

    /**
     * @param class-string<FileLoader> $loader
     */
    #[Test]
    #[DataProvider('formats')]
    public function the_rules_are_read_from(string $file, string $loader, string $contents): void
    {
        $this->assertBothRulesApply($this->containerConfiguredBy($file, $loader, $contents));
    }

    /**
     * Symfony 7.4 deprecates XML configuration and 8.0 drops it, hence the ignored notice.
     */
    #[Test]
    #[IgnoreDeprecations]
    public function the_rules_are_read_from_xml(): void
    {
        $this->assertBothRulesApply($this->containerConfiguredBy('guard.xml', XmlFileLoader::class, self::XML));
    }

    private const string FLAGS_YAML = <<<'YAML'
        ajajaj_state_guard:
            include:
                namespaces: ['Symfony\Component\DependencyInjection\ParameterBag']
            safe_to_keep_between_requests:
                classes: ['Symfony\Component\DependencyInjection\ParameterBag\ParameterBag']
            not_safe_to_keep_between_requests:
                classes: ['Symfony\Component\DependencyInjection\ParameterBag\FrozenParameterBag']
        YAML;

    private const string FLAGS_PHP_ARRAY = <<<'PHP'
        <?php

        namespace Symfony\Component\DependencyInjection\Loader\Configurator;

        return App::config([
            'ajajaj_state_guard' => [
                'include' => ['namespaces' => ['Symfony\Component\DependencyInjection\ParameterBag']],
                'safe_to_keep_between_requests' => [
                    'classes' => ['Symfony\Component\DependencyInjection\ParameterBag\ParameterBag'],
                ],
                'not_safe_to_keep_between_requests' => [
                    'classes' => ['Symfony\Component\DependencyInjection\ParameterBag\FrozenParameterBag'],
                ],
            ],
        ]);
        PHP;

    private const string FLAGS_XML = <<<'XML'
        <?xml version="1.0" encoding="UTF-8" ?>
        <container xmlns="http://symfony.com/schema/dic/services"
            xmlns:guard="http://example.org/schema/dic/ajajaj_state_guard">
            <guard:config>
                <guard:include>
                    <guard:namespace>Symfony\Component\DependencyInjection\ParameterBag</guard:namespace>
                </guard:include>
                <guard:safe_to_keep_between_requests>
                    <guard:class>Symfony\Component\DependencyInjection\ParameterBag\ParameterBag</guard:class>
                </guard:safe_to_keep_between_requests>
                <guard:not_safe_to_keep_between_requests>
                    <guard:class>Symfony\Component\DependencyInjection\ParameterBag\FrozenParameterBag</guard:class>
                </guard:not_safe_to_keep_between_requests>
            </guard:config>
        </container>
        XML;

    /**
     * @return iterable<string, array{string, class-string<FileLoader>, string}>
     */
    public static function formatsWithFlags(): iterable
    {
        yield 'YAML' => ['guard.yaml', YamlFileLoader::class, self::FLAGS_YAML];
        yield 'PHP returning an array' => ['guard.php', PhpFileLoader::class, self::FLAGS_PHP_ARRAY];
    }

    /**
     * @param class-string<FileLoader> $loader
     */
    #[Test]
    #[DataProvider('formatsWithFlags')]
    public function the_flags_are_read_from(string $file, string $loader, string $contents): void
    {
        $this->assertBothFlagsApply($this->containerConfiguredBy($file, $loader, $contents));
    }

    #[Test]
    #[IgnoreDeprecations]
    public function the_flags_are_read_from_xml(): void
    {
        $this->assertBothFlagsApply($this->containerConfiguredBy('guard.xml', XmlFileLoader::class, self::FLAGS_XML));
    }

    #[Test]
    public function without_any_configuration_the_defaults_apply(): void
    {
        $container = $this->containerWithTheBundle();
        $container->compile();

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function the_bundle_alone_switches_the_guard_on(): void
    {
        $class = $this->declareClass('CartMemo', '{ public ?string $lastCustomer = null; }');
        $container = $this->containerWithTheBundle();
        $container->register('ajajaj.test.shop', $class)->setPublic(true);

        $this->expectException(ServiceKeepsUnsafeState::class);
        $this->expectExceptionMessageMatches('/lastCustomer/');

        $container->compile();
    }

    /**
     * Without this line the guard is off and nothing else says so.
     */
    #[Test]
    public function the_application_registers_the_guard_everywhere(): void
    {
        $bundles = require \dirname(__DIR__, 2) . '/config/bundles.php';

        self::assertIsArray($bundles);
        self::assertSame(['all' => true], $bundles[AjajajStateGuardBundle::class] ?? null);
    }

    private function containerWithTheBundle(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', \dirname(__DIR__, 2));
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', $this->temporaryProject());

        $bundle = new AjajajStateGuardBundle();
        $extension = $bundle->getContainerExtension();
        self::assertNotNull($extension);
        $container->registerExtension($extension);
        // As the kernel does for every bundle, so that it is loaded with or without a file.
        $container->loadFromExtension($extension->getAlias(), []);
        $bundle->build($container);

        return $container;
    }

    /**
     * @param class-string<FileLoader> $loader
     */
    private function containerConfiguredBy(string $file, string $loader, string $contents): ContainerBuilder
    {
        $container = $this->containerWithTheBundle();
        \file_put_contents($this->temporaryProject() . '/' . $file, $contents);
        (new $loader($container, new FileLocator($this->temporaryProject()), 'test'))->load($file);
        $container->register('ajajaj.test.vendor', ParameterBag::class)->setPublic(true);

        return $container;
    }

    /**
     * Two children of the class flagged safe: one is answered for by the other flag, so only
     * the second is asked. Either flag going unread changes that.
     */
    private function assertBothFlagsApply(ContainerBuilder $container): void
    {
        $container->register('ajajaj.test.frozen', FrozenParameterBag::class)->setPublic(true);
        $container->register('ajajaj.test.env', EnvPlaceholderParameterBag::class)->setPublic(true);
        $container->removeDefinition('ajajaj.test.vendor');

        try {
            $container->compile();
            self::fail('Expected the unflagged child to be asked.');
        } catch (ChildOfSafeClassNotFlagged $question) {
            self::assertStringContainsString(EnvPlaceholderParameterBag::class . ' extends ', $question->getMessage());
            self::assertStringNotContainsString(FrozenParameterBag::class, $question->getMessage());
        }
    }

    private function assertBothRulesApply(ContainerBuilder $container): void
    {
        try {
            $container->compile();
            self::fail('Expected the included vendor class to be refused.');
        } catch (ServiceKeepsUnsafeState $refusal) {
            self::assertStringContainsString('parameters', $refusal->getMessage());
            self::assertStringNotContainsString('resolved', $refusal->getMessage());
        }
    }
}
