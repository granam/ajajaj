<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Worker;

use Ajajaj\Worker\Exception\InvalidStateGuardRule;
use Ajajaj\Worker\Exception\StateKeptBetweenRequests;
use Ajajaj\Worker\StateGuardRules;
use Ajajaj\Worker\WorkerStateGuardPass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

/**
 * What a project says about the guard's reach. `ParameterBag` stands in for a plugin installed
 * under `vendor/`: a real class from a real vendor file, holding mutable state.
 */
class StateGuardRulesTest extends TestCase
{
    use DeclaresTemporaryClasses;

    private const string TWO_PROPERTIES = '{ public ?string $lastCustomer = null; public ?string $lastLocale = null; }';

    private const string VENDOR_NAMESPACE = 'Symfony\\Component\\DependencyInjection\\ParameterBag';

    private const string VENDOR_DIRECTORY = 'vendor/symfony/dependency-injection/ParameterBag';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function rulesReachingTheVendorClass(): iterable
    {
        yield 'a namespace' => ['namespaces', self::VENDOR_NAMESPACE];
        yield 'a namespace with a trailing separator' => ['namespaces', self::VENDOR_NAMESPACE . '\\'];
        yield 'a class' => ['classes', ParameterBag::class];
        yield 'a class with a leading separator' => ['classes', '\\' . ParameterBag::class];
        yield 'a directory relative to the project' => ['directories', self::VENDOR_DIRECTORY];
        yield 'a directory under a parameter' => ['directories', '%kernel.project_dir%/' . self::VENDOR_DIRECTORY];
    }

    #[Test]
    #[DataProvider('rulesReachingTheVendorClass')]
    public function including_brings_vendor_code_into_the_guard(string $kind, string $entry): void
    {
        $refusal = $this->refusalOf(ParameterBag::class, include: [$kind => [$entry]]);

        self::assertStringContainsString('parameters', $refusal);
    }

    #[Test]
    public function without_a_rule_the_vendor_class_is_left_alone(): void
    {
        $this->assertAccepted(ParameterBag::class);
    }

    #[Test]
    public function including_a_property_brings_in_that_property_alone(): void
    {
        $refusal = $this->refusalOf(ParameterBag::class, include: ['properties' => [ParameterBag::class . '::$parameters']]);

        self::assertStringContainsString('parameters', $refusal);
        self::assertStringNotContainsString('resolved', $refusal);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function kindsOfExclusion(): iterable
    {
        yield 'namespace' => ['namespaces'];
        yield 'class' => ['classes'];
        yield 'directory' => ['directories'];
    }

    #[Test]
    #[DataProvider('kindsOfExclusion')]
    public function excluding_takes_a_projects_own_class_out_of_the_guard(string $kind): void
    {
        $class = $this->declareClass('Cart\\CartMemo', self::TWO_PROPERTIES, 'cart');
        $entry = [
            'namespaces' => $this->temporaryNamespace() . '\\Cart',
            'classes' => $class,
            'directories' => $this->temporaryProject() . '/cart',
        ][$kind];

        $this->assertAccepted($class, exclude: [$kind => [$entry]]);
    }

    #[Test]
    public function a_namespace_does_not_match_a_longer_name_beside_it(): void
    {
        $class = $this->declareClass('CartHistory\\Memo', self::TWO_PROPERTIES);
        $this->declareClass('Cart\\Memo', self::TWO_PROPERTIES, 'cart');
        $container = $this->containerWith($class, exclude: ['namespaces' => [$this->temporaryNamespace() . '\\Cart']]);
        $container->register('ajajaj.test.sibling', $this->temporaryNamespace() . '\\Cart\\Memo')->setPublic(true);

        $this->expectException(StateKeptBetweenRequests::class);
        $this->expectExceptionMessageMatches('/CartHistory/');

        (new WorkerStateGuardPass())->process($container);
    }

    #[Test]
    public function excluding_a_property_leaves_the_others_checked(): void
    {
        $class = $this->declareClass('CartMemo', self::TWO_PROPERTIES);

        $refusal = $this->refusalOf($class, exclude: ['properties' => [$class . '::$lastCustomer']]);

        self::assertStringContainsString('lastLocale', $refusal);
        self::assertStringNotContainsString('lastCustomer', $refusal);
    }

    #[Test]
    public function a_property_may_be_written_without_its_dollar_sign(): void
    {
        $class = $this->declareClass('CartMemo', '{ public ?string $lastCustomer = null; }');

        $this->assertAccepted($class, exclude: ['properties' => [$class . '::lastCustomer']]);
    }

    #[Test]
    public function excluding_a_parent_takes_out_only_what_the_parent_declares(): void
    {
        $parent = $this->declareClass('Base', '{ private ?string $fromParent = null; }');
        $child = $this->declareClass('Child', 'extends Base { public ?string $ownState = null; }');

        $refusal = $this->refusalOf($child, exclude: ['classes' => [$parent]]);

        self::assertStringContainsString('ownState', $refusal);
        self::assertStringNotContainsString('fromParent', $refusal);
    }

    #[Test]
    public function excluding_a_class_takes_out_what_it_inherits_too(): void
    {
        $this->declareClass('Base', '{ private ?string $fromParent = null; }');
        $child = $this->declareClass('Child', 'extends Base { public ?string $ownState = null; }');

        $this->assertAccepted($child, exclude: ['classes' => [$child]]);
    }

    #[Test]
    public function an_inherited_property_can_be_excluded_for_one_child(): void
    {
        $parent = $this->declareClass('Base', '{ private ?string $fromParent = null; }');
        $child = $this->declareClass('Child', 'extends Base {}');
        $sibling = $this->declareClass('Sibling', 'extends Base {}');
        $container = $this->containerWith($child, exclude: ['properties' => [$child . '::$fromParent']]);
        $container->register('ajajaj.test.sibling', $sibling)->setPublic(true);

        try {
            (new WorkerStateGuardPass())->process($container);
            self::fail('Expected the sibling to be refused.');
        } catch (StateKeptBetweenRequests $refusal) {
            self::assertStringContainsString('ajajaj.test.sibling', $refusal->getMessage());
            self::assertStringNotContainsString('ajajaj.test.subject', $refusal->getMessage());
            self::assertStringContainsString($parent, $refusal->getMessage());
        }
    }

    #[Test]
    public function a_property_rule_leaves_a_parents_private_namesake_checked(): void
    {
        $parent = $this->declareClass('Base', '{ private ?string $cache = null; }');
        $this->declareClass('Middle', 'extends Base {}');
        $child = $this->declareClass('Child', 'extends Middle { private ?string $cache = null; }');

        $refusal = $this->refusalOf($child, exclude: ['properties' => [$child . '::$cache']]);

        self::assertStringContainsString('(' . $child . '): cache (from ' . $parent . ")\n", $refusal);
    }

    #[Test]
    public function an_included_property_outweighs_an_excluded_class(): void
    {
        $class = $this->declareClass('CartMemo', self::TWO_PROPERTIES);

        $refusal = $this->refusalOf(
            $class,
            include: ['properties' => [$class . '::$lastCustomer']],
            exclude: ['classes' => [$class]],
        );

        self::assertStringContainsString('lastCustomer', $refusal);
        self::assertStringNotContainsString('lastLocale', $refusal);
    }

    #[Test]
    public function an_included_class_outweighs_an_excluded_namespace(): void
    {
        $class = $this->declareClass('CartMemo', self::TWO_PROPERTIES);

        $this->refusalOf($class, include: ['classes' => [$class]], exclude: ['namespaces' => [$this->temporaryNamespace()]]);
    }

    #[Test]
    public function an_excluded_class_outweighs_an_included_directory(): void
    {
        $this->assertAccepted(
            ParameterBag::class,
            include: ['directories' => [self::VENDOR_DIRECTORY]],
            exclude: ['classes' => [ParameterBag::class]],
        );
    }

    #[Test]
    public function the_longer_namespace_wins(): void
    {
        $class = $this->declareClass('Cart\\CartMemo', self::TWO_PROPERTIES);

        $this->assertAccepted(
            $class,
            include: ['namespaces' => [$this->temporaryNamespace()]],
            exclude: ['namespaces' => [$this->temporaryNamespace() . '\\Cart']],
        );
        $this->refusalOf(
            $class,
            include: ['namespaces' => [$this->temporaryNamespace() . '\\Cart']],
            exclude: ['namespaces' => [$this->temporaryNamespace()]],
        );
    }

    #[Test]
    public function the_deeper_directory_wins(): void
    {
        $class = $this->declareClass('CartMemo', self::TWO_PROPERTIES, 'src/Cart');
        $outer = $this->temporaryProject() . '/src';
        $inner = $this->temporaryProject() . '/src/Cart';

        $this->assertAccepted($class, include: ['directories' => [$outer]], exclude: ['directories' => [$inner]]);
        $this->refusalOf($class, include: ['directories' => [$inner]], exclude: ['directories' => [$outer]]);
    }

    #[Test]
    public function a_namespace_and_a_directory_that_disagree_stop_the_build(): void
    {
        $this->expectException(InvalidStateGuardRule::class);
        $this->expectExceptionMessageMatches('/ParameterBag.*add a class rule/s');

        $this->process($this->containerWith(
            ParameterBag::class,
            include: ['namespaces' => [self::VENDOR_NAMESPACE]],
            exclude: ['directories' => [self::VENDOR_DIRECTORY]],
        ));
    }

    #[Test]
    public function an_entry_both_included_and_excluded_stops_the_build(): void
    {
        $this->expectException(InvalidStateGuardRule::class);
        $this->expectExceptionMessageMatches('/both include and exclude/');

        $this->process($this->containerWith(
            ParameterBag::class,
            include: ['classes' => [ParameterBag::class]],
            exclude: ['classes' => ['\\' . ParameterBag::class]],
        ));
    }

    /**
     * A misspelled rule would otherwise leave code unchecked and say nothing.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function rulesNamingNothing(): iterable
    {
        yield 'a missing directory' => ['directories', 'vendor/acme/no-such-plugin', '/no such directory/'];
        yield 'an unknown class' => ['classes', 'Acme\\NoSuchClass', '/no such class/'];
        yield 'an interface' => ['classes', \Countable::class, '/not a class/'];
        yield 'a namespace holding no service' => ['namespaces', 'Acme\\NoSuchNamespace', '/no registered class/'];
        yield 'a directory holding no service' => ['directories', 'docs', '/no registered class/'];
        // It exists, but the guard only ever looks at what the container registers.
        yield 'a class that is no service' => ['classes', \ArrayObject::class, '/registers neither/'];
        yield 'a property of a class that is no service' => ['properties', \Exception::class . '::$message', '/registers neither/'];
        yield 'a property without its class' => ['properties', 'parameters', '/Class::\$property/'];
        yield 'an unknown property' => ['properties', ParameterBag::class . '::$noSuchProperty', '/no such property/'];
        yield 'a property of an unknown class' => ['properties', 'Acme\\NoSuchClass::$any', '/no such class/'];
    }

    #[Test]
    #[DataProvider('rulesNamingNothing')]
    public function a_rule_that_names_nothing_stops_the_build(string $kind, string $entry, string $reason): void
    {
        foreach (['include', 'exclude'] as $side) {
            try {
                $this->process($this->containerWith(ParameterBag::class, ...[$side => [$kind => [$entry]]]));
                self::fail(\sprintf('Expected the %s rule to be refused.', $side));
            } catch (InvalidStateGuardRule $refusal) {
                self::assertMatchesRegularExpression($reason, $refusal->getMessage());
                self::assertStringContainsString($side . '.' . $kind, $refusal->getMessage());
            }
        }
    }

    #[Test]
    public function a_property_the_parent_keeps_private_is_not_nothing(): void
    {
        $this->declareClass('Base', '{ private ?string $fromParent = null; }');
        $child = $this->declareClass('Child', 'extends Base {}');

        $this->assertAccepted($child, exclude: ['properties' => [$child . '::$fromParent']]);
    }

    /**
     * PHP reports the using class as the declarer, so a library trait's state is the project
     * class's own, and only a rule on that class can take it out.
     */
    #[Test]
    public function a_library_traits_property_counts_as_the_projects_own(): void
    {
        $class = $this->declareClass('Importer', '{ use \\Psr\\Log\\LoggerAwareTrait; }');

        $refusal = $this->refusalOf($class);

        self::assertStringContainsString('logger', $refusal);
        $this->assertAccepted($class, exclude: ['properties' => [$class . '::$logger']]);
    }

    /**
     * `include` only says what is looked at. Whether looked-at state is safe is for a mark or a
     * flag to say.
     */
    #[Test]
    public function including_does_not_override_a_property_marked_safe(): void
    {
        $class = $this->declareClass(
            'CartMemo',
            '{ #[\\Ajajaj\\Worker\\SafeToKeepBetweenRequests] public ?string $builtOnce = null; }',
        );

        $this->assertAccepted($class, include: ['classes' => [$class], 'properties' => [$class . '::$builtOnce']]);
    }

    /**
     * @param array<string, list<string>> $include
     * @param array<string, list<string>> $exclude
     */
    private function containerWith(string $class, array $include = [], array $exclude = []): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', \dirname(__DIR__, 2));
        $container->setParameter(StateGuardRules::PARAMETER, ['include' => $include, 'exclude' => $exclude]);
        $container->register('ajajaj.test.subject', $class)->setPublic(true);

        return $container;
    }

    private function process(ContainerBuilder $container): void
    {
        (new WorkerStateGuardPass())->process($container);
    }

    /**
     * @param array<string, list<string>> $include
     * @param array<string, list<string>> $exclude
     */
    private function assertAccepted(string $class, array $include = [], array $exclude = []): void
    {
        $this->process($this->containerWith($class, $include, $exclude));

        $this->addToAssertionCount(1);
    }

    /**
     * @param array<string, list<string>> $include
     * @param array<string, list<string>> $exclude
     */
    private function refusalOf(string $class, array $include = [], array $exclude = []): string
    {
        try {
            $this->process($this->containerWith($class, $include, $exclude));
        } catch (StateKeptBetweenRequests $refusal) {
            $this->addToAssertionCount(1);

            return $refusal->getMessage();
        }

        self::fail(\sprintf('Expected the pass to refuse %s.', $class));
    }
}
