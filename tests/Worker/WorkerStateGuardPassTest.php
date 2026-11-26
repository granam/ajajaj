<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Worker;

use Ajajaj\Worker\Exception\StateKeptBetweenRequests;
use Ajajaj\Worker\Exception\UnflaggedChildOfSafeClass;
use Ajajaj\Worker\SafeToKeepBetweenRequests;
use Ajajaj\Worker\WorkerStateGuardPass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The pass is what carries the worker-mode rule for a shop built on this core, so it is
 * tested against a container built here rather than through the application's own. The
 * application container proves only that today's services pass; these prove the rule still
 * refuses what it is meant to refuse.
 */
class WorkerStateGuardPassTest extends TestCase
{
    use DeclaresTemporaryClasses;

    private function containerWith(string $class): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register('ajajaj.test.subject', $class)->setPublic(true);

        return $container;
    }

    /**
     * As autoconfiguration leaves a resettable service: with the tag the kernel resets by.
     */
    private function containerResetting(string $class): ContainerBuilder
    {
        $container = $this->containerWith($class);
        $container->getDefinition('ajajaj.test.subject')->addTag('kernel.reset', ['method' => 'reset']);

        return $container;
    }

    private function process(ContainerBuilder $container): void
    {
        (new WorkerStateGuardPass())->process($container);
    }

    #[Test]
    public function it_refuses_a_shared_service_holding_mutable_state(): void
    {
        $this->expectException(StateKeptBetweenRequests::class);
        $this->expectExceptionMessageMatches('/ajajaj\.test\.subject/');
        $this->expectExceptionMessageMatches('/memoised/');

        $this->process($this->containerWith(StatefulSubject::class));
    }

    #[Test]
    public function it_accepts_a_readonly_service(): void
    {
        $this->process($this->containerWith(ReadonlySubject::class));

        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function it_accepts_a_service_that_can_reset_itself(): void
    {
        $this->process($this->containerResetting(ResettableSubject::class));

        $this->expectNotToPerformAssertions();
    }

    /**
     * The interface alone resets nothing: the kernel calls only services tagged for it.
     */
    #[Test]
    public function it_refuses_a_resettable_service_the_kernel_is_not_told_to_reset(): void
    {
        $this->expectException(StateKeptBetweenRequests::class);
        $this->expectExceptionMessageMatches('/ResettableSubject.*kernel\.reset/s');

        $this->process($this->containerWith(ResettableSubject::class));
    }

    /**
     * Compiled by Symfony's own passes, which move a decorated service's tags to its decorator,
     * so no tag here is added by hand.
     */
    #[Test]
    public function it_accepts_a_resettable_service_whose_reset_moved_to_its_decorators(): void
    {
        $this->decoratedTwice(autoconfigured: true)->compile();

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function it_refuses_a_decorated_service_when_no_decorator_is_tagged_either(): void
    {
        $this->expectException(StateKeptBetweenRequests::class);
        $this->expectExceptionMessageMatches('/ResettableSubject.*kernel\.reset/s');

        $this->decoratedTwice(autoconfigured: false)->compile();
    }

    #[Test]
    public function it_follows_the_tag_through_a_decorator_of_the_decorator(): void
    {
        $container = $this->compilingAsTheFrameworkDoes(autoconfigured: true);
        $this->decorate($container, 'ajajaj.test.first', 'ajajaj.test.subject');
        $this->decorate($container, 'ajajaj.test.second', 'ajajaj.test.first');

        $container->compile();

        $this->addToAssertionCount(1);
    }

    /**
     * Whoever asks for the service by its own id goes round such a decorator.
     */
    #[Test]
    public function it_does_not_count_the_tag_of_a_decorator_over_an_alias(): void
    {
        $container = $this->compilingAsTheFrameworkDoes(autoconfigured: false);
        $container->setAlias('ajajaj.test.alias', 'ajajaj.test.subject');
        $this->decorate($container, 'ajajaj.test.decorator', 'ajajaj.test.alias')->setAutoconfigured(true);

        $this->expectException(StateKeptBetweenRequests::class);
        $this->expectExceptionMessageMatches('/ResettableSubject.*kernel\.reset/s');

        $container->compile();
    }

    /**
     * The kernel resets only what the container keeps.
     */
    #[Test]
    public function it_does_not_count_a_tag_moved_to_a_decorator_that_is_not_shared(): void
    {
        $container = $this->compilingAsTheFrameworkDoes(autoconfigured: true);
        $this->decorate($container, 'ajajaj.test.decorator', 'ajajaj.test.subject')->setShared(false);

        $this->expectException(StateKeptBetweenRequests::class);
        $this->expectExceptionMessageMatches('/ResettableSubject.*kernel\.reset/s');

        $container->compile();
    }

    /**
     * Symfony keeps no record that its tag moved on, and it stays fetchable by its own id.
     */
    #[Test]
    public function it_refuses_a_stateful_inner_one_of_two_decorators_of_one_id(): void
    {
        $container = $this->compilingAsTheFrameworkDoes(autoconfigured: true);
        $this->decorate($container, 'ajajaj.test.inner_decorator', 'ajajaj.test.subject', 1)
            ->setClass(StatefulDecoratorSubject::class);
        $this->decorate($container, 'ajajaj.test.outer_decorator', 'ajajaj.test.subject');

        $this->expectException(StateKeptBetweenRequests::class);
        $this->expectExceptionMessageMatches('/StatefulDecoratorSubject/');

        $container->compile();
    }

    #[Test]
    public function it_accepts_a_stateful_decorator_that_is_itself_decorated(): void
    {
        $container = $this->compilingAsTheFrameworkDoes(autoconfigured: true);
        $this->decorate($container, 'ajajaj.test.first', 'ajajaj.test.subject')
            ->setClass(StatefulDecoratorSubject::class);
        $this->decorate($container, 'ajajaj.test.second', 'ajajaj.test.first');

        $container->compile();

        $this->addToAssertionCount(1);
    }

    private function decoratedTwice(bool $autoconfigured): ContainerBuilder
    {
        $container = $this->compilingAsTheFrameworkDoes($autoconfigured);

        foreach (['ajajaj.test.inner_decorator' => 1, 'ajajaj.test.outer_decorator' => 0] as $decorator => $priority) {
            $this->decorate($container, $decorator, 'ajajaj.test.subject', $priority)->setAutoconfigured($autoconfigured);
        }

        return $container;
    }

    private function compilingAsTheFrameworkDoes(bool $autoconfigured): ContainerBuilder
    {
        $container = new ContainerBuilder();
        // As FrameworkBundle sets both up.
        $container->setParameter('container.behavior_describing_tags', ['kernel.reset']);
        $container->registerForAutoconfiguration(ResetInterface::class)->addTag('kernel.reset', ['method' => 'reset']);
        $container->register('ajajaj.test.subject', ResettableSubject::class)
            ->setAutoconfigured($autoconfigured)
            ->setPublic(true);
        $container->addCompilerPass(new WorkerStateGuardPass(), PassConfig::TYPE_BEFORE_REMOVING, -16);

        return $container;
    }

    private function decorate(ContainerBuilder $container, string $id, string $decorated, int $priority = 0): Definition
    {
        return $container->register($id, ResettableDecoratorSubject::class)
            ->setDecoratedService($decorated, priority: $priority)
            ->addArgument(new Reference('.inner'))
            ->setAutoconfigured(true);
    }

    #[Test]
    public function it_accepts_a_class_marked_safe_with_a_reason(): void
    {
        $this->process($this->containerWith(SafeClassWithReasonSubject::class));

        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function it_accepts_a_class_marked_safe_without_a_reason(): void
    {
        $this->process($this->containerWith(SafeClassSubject::class));

        $this->expectNotToPerformAssertions();
    }

    /**
     * A class flag neither passes down in silence nor goes unmentioned.
     */
    #[Test]
    public function it_asks_a_child_of_a_safe_class_to_be_flagged(): void
    {
        $this->expectException(UnflaggedChildOfSafeClass::class);
        $this->expectExceptionMessageMatches('/ChildOfSafeClassSubject extends .*NotSafeToKeepBetweenRequests/s');

        $this->process($this->containerWith(ChildOfSafeClassSubject::class));
    }

    /**
     * A new instance per injection cannot carry its own state between requests, so the rule
     * must not invent a concern about it. A static property is another matter, below.
     */
    #[Test]
    public function it_ignores_a_service_that_is_not_shared(): void
    {
        $container = $this->containerWith(StatefulSubject::class);
        $container->getDefinition('ajajaj.test.subject')->setShared(false);

        $this->process($container);

        $this->expectNotToPerformAssertions();
    }

    /**
     * Autowiring registers every class under the PSR-4 root as a candidate definition, so
     * entities and DTOs are in the container without ever being fetched from it. Reporting
     * an entity's own fields as worker state would make the rule absurd and train people to
     * annotate their way past it.
     */
    #[Test]
    public function it_ignores_a_definition_nothing_can_reach(): void
    {
        $container = $this->containerWith(StatefulSubject::class);
        $container->getDefinition('ajajaj.test.subject')->setPublic(false);

        $this->process($container);

        $this->expectNotToPerformAssertions();
    }

    /**
     * The indirect wirings are the ones that matter, because they are how this core's seams
     * are wired — a pipeline hook is collected by tag, the idempotency store is reached
     * through a locator. All three were false negatives when this pass was first written:
     * a private definition reached only that way looked unreachable, so the extension
     * points a plugin author actually writes were the ones exempt from the rule.
     */
    #[Test]
    public function it_sees_a_service_collected_by_tag(): void
    {
        $container = $this->containerWith(StatefulSubject::class);
        $container->getDefinition('ajajaj.test.subject')->setPublic(false)->addTag('ajajaj.test.thing');
        $container->register('ajajaj.test.consumer', ReadonlySubject::class)
            ->setPublic(true)
            ->setArguments([new TaggedIteratorArgument('ajajaj.test.thing')]);

        $this->expectException(StateKeptBetweenRequests::class);

        $this->process($container);
    }

    #[Test]
    public function it_sees_a_service_held_in_a_locator(): void
    {
        $container = $this->containerWith(StatefulSubject::class);
        $container->getDefinition('ajajaj.test.subject')->setPublic(false);
        $container->register('ajajaj.test.consumer', ReadonlySubject::class)
            ->setPublic(true)
            ->setArguments([new ServiceLocatorArgument([
                'subject' => new Reference('ajajaj.test.subject'),
            ])]);

        $this->expectException(StateKeptBetweenRequests::class);

        $this->process($container);
    }

    #[Test]
    public function it_sees_a_service_reached_through_decoration(): void
    {
        $container = $this->containerWith(StatefulSubject::class);
        $container->getDefinition('ajajaj.test.subject')->setPublic(false);
        $container->register('ajajaj.test.decorator', ReadonlySubject::class)
            ->setPublic(true)
            ->setDecoratedService('ajajaj.test.subject');

        $this->expectException(StateKeptBetweenRequests::class);

        $this->process($container);
    }

    /**
     * The shape a locator actually has by the time this pass runs. `ServiceLocatorTagPass`
     * runs during optimization, before `TYPE_BEFORE_REMOVING`, and rewrites `!service_locator`
     * into a generated definition whose map holds closure-wrapped references — so unwrapping
     * only the pre-resolution argument missed every locator in a real container while passing
     * a test built by hand.
     */
    #[Test]
    public function it_sees_a_service_behind_a_resolved_locator(): void
    {
        $container = $this->containerWith(StatefulSubject::class);
        $container->getDefinition('ajajaj.test.subject')->setPublic(false);
        $container->register('ajajaj.test.locator', ServiceLocator::class)
            ->setPublic(true)
            ->setArguments([[
                'subject' => new ServiceClosureArgument(new Reference('ajajaj.test.subject')),
            ]]);

        $this->expectException(StateKeptBetweenRequests::class);

        $this->process($container);
    }

    #[Test]
    public function it_sees_a_service_used_only_as_a_factory(): void
    {
        $container = $this->containerWith(StatefulSubject::class);
        $container->getDefinition('ajajaj.test.subject')->setPublic(false);
        $container->register('ajajaj.test.made', ReadonlySubject::class)
            ->setPublic(true)
            ->setFactory([new Reference('ajajaj.test.subject'), 'build']);

        $this->expectException(StateKeptBetweenRequests::class);

        $this->process($container);
    }

    #[Test]
    public function it_sees_a_service_used_only_as_a_configurator(): void
    {
        $container = $this->containerWith(StatefulSubject::class);
        $container->getDefinition('ajajaj.test.subject')->setPublic(false);
        $container->register('ajajaj.test.configured', ReadonlySubject::class)
            ->setPublic(true)
            ->setConfigurator([new Reference('ajajaj.test.subject'), 'configure']);

        $this->expectException(StateKeptBetweenRequests::class);

        $this->process($container);
    }

    /**
     * An abstract base is never registered as a service, so state declared there is checked
     * nowhere unless a subclass carries it — which made inheriting all of one's state a way
     * past the rule.
     */
    #[Test]
    public function it_refuses_state_a_service_inherits(): void
    {
        $container = $this->containerWith(ChildOfStatefulSubject::class);

        $this->expectException(StateKeptBetweenRequests::class);
        $this->expectExceptionMessageMatches('/inherited/');
        $this->expectExceptionMessageMatches('/ParentWithState/');

        $this->process($container);
    }

    /**
     * PHP lists a parent's public and protected properties on the child and leaves out the
     * private ones, which made `private` on a base class a way past the rule.
     */
    #[Test]
    public function it_refuses_private_state_a_service_inherits(): void
    {
        $this->expectException(StateKeptBetweenRequests::class);
        $this->expectExceptionMessageMatches('/privatelyInherited \(from .*ParentWithPrivateState\)/');

        $this->process($this->containerWith(ChildOfPrivatelyStatefulSubject::class));
    }

    #[Test]
    public function it_refuses_private_state_inherited_from_further_up(): void
    {
        $this->expectException(StateKeptBetweenRequests::class);
        $this->expectExceptionMessageMatches('/privatelyInherited \(from .*ParentWithPrivateState\)/');

        $this->process($this->containerWith(GrandchildOfPrivatelyStatefulSubject::class));
    }

    #[Test]
    public function it_accepts_private_readonly_state_a_service_inherits(): void
    {
        $this->process($this->containerWith(ChildOfPrivateReadonlySubject::class));

        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function it_refuses_a_static_property(): void
    {
        $this->expectException(StateKeptBetweenRequests::class);
        $this->expectExceptionMessageMatches('/static rememberedByClass/');

        $this->process($this->containerWith(StaticallyStatefulSubject::class));
    }

    #[Test]
    public function it_refuses_a_static_property_on_a_service_that_is_not_shared(): void
    {
        $container = $this->containerWith(StaticallyStatefulSubject::class);
        $container->getDefinition('ajajaj.test.subject')->setShared(false);

        $this->expectException(StateKeptBetweenRequests::class);

        $this->process($container);
    }

    #[Test]
    public function it_refuses_a_static_property_on_a_class_nothing_can_reach(): void
    {
        $container = $this->containerWith(StaticallyStatefulSubject::class);
        $container->getDefinition('ajajaj.test.subject')->setPublic(false);

        $this->expectException(StateKeptBetweenRequests::class);

        $this->process($container);
    }

    #[Test]
    public function it_refuses_a_private_static_property_a_class_inherits(): void
    {
        $this->expectException(StateKeptBetweenRequests::class);
        $this->expectExceptionMessageMatches('/static calls \(from .*ParentWithPrivateStaticState\)/');

        $this->process($this->containerWith(ChildOfStaticallyStatefulParent::class));
    }

    #[Test]
    public function it_reports_only_the_static_state_of_a_service_that_is_not_shared(): void
    {
        $container = $this->containerWith(StaticAndInstanceSubject::class);
        $container->getDefinition('ajajaj.test.subject')->setShared(false);

        try {
            $this->process($container);
            self::fail('Expected the pass to refuse the static property.');
        } catch (StateKeptBetweenRequests $refusal) {
            self::assertStringContainsString('static perClass', $refusal->getMessage());
            self::assertStringNotContainsString('perInstance', $refusal->getMessage());
        }
    }

    #[Test]
    public function it_accepts_a_static_property_of_a_service_that_can_reset_itself(): void
    {
        $this->process($this->containerResetting(ResettableStaticSubject::class));

        $this->expectNotToPerformAssertions();
    }

    /**
     * The kernel resets only the instances the container keeps, so `reset()` on any other
     * class is never called between requests.
     */
    #[Test]
    public function it_refuses_a_static_property_that_nothing_will_reset(): void
    {
        $container = $this->containerResetting(ResettableStaticSubject::class);
        $container->getDefinition('ajajaj.test.subject')->setShared(false);

        $this->expectException(StateKeptBetweenRequests::class);

        $this->process($container);
    }

    #[Test]
    public function it_accepts_properties_marked_safe_to_keep_between_requests(): void
    {
        $this->process($this->containerWith(SafeStateSubject::class));

        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function it_accepts_a_parents_private_property_marked_safe(): void
    {
        $this->process($this->containerWith(ChildOfSafeStateParent::class));

        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function it_accepts_a_promoted_constructor_property_marked_safe(): void
    {
        $this->process($this->containerWith(PromotedSafeSubject::class));

        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function it_still_refuses_an_unmarked_property_beside_a_marked_one(): void
    {
        try {
            $this->process($this->containerWith(PartlyMarkedSubject::class));
            self::fail('Expected the pass to refuse the unmarked property.');
        } catch (StateKeptBetweenRequests $refusal) {
            self::assertStringContainsString('leftUnmarked', $refusal->getMessage());
            self::assertStringNotContainsString('markedOne', $refusal->getMessage());
        }
    }

    /**
     * A shop's own code is checked wherever it lives and whatever it is called, with nothing
     * to set up: the core's namespace says nothing about it.
     */
    #[Test]
    public function it_refuses_a_shop_service_outside_the_core_namespace(): void
    {
        $class = $this->declareClass('Cart\\CartMemo', '{ public ?string $lastCustomer = null; }');

        $this->expectException(StateKeptBetweenRequests::class);
        $this->expectExceptionMessageMatches('/lastCustomer/');

        $this->process($this->containerWith($class));
    }

    /**
     * A vendor base class is not ours to make readonly or resettable, so demanding it would
     * leave a downstream shop unable to build with an ordinary library class. Doctrine's
     * `AbstractFixture` is the real case: it declares `$referenceRepository`, and every
     * fixture in this project inherits it.
     */
    #[Test]
    public function it_ignores_state_inherited_from_php_itself(): void
    {
        $this->process($this->containerWith(ExtendsVendorState::class));

        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function it_reports_only_a_shops_own_state_on_top_of_a_library_class(): void
    {
        $class = $this->declareClass(
            'ShopParameters',
            'extends \\Symfony\\Component\\DependencyInjection\\ParameterBag\\ParameterBag { public ?string $lastCustomer = null; }',
        );

        try {
            $this->process($this->containerWith($class));
            self::fail('Expected the pass to refuse the shop property.');
        } catch (StateKeptBetweenRequests $refusal) {
            self::assertStringContainsString('lastCustomer', $refusal->getMessage());
            self::assertStringNotContainsString('resolved', $refusal->getMessage());
        }
    }

    #[Test]
    public function it_names_every_way_out_when_it_refuses(): void
    {
        $this->expectException(StateKeptBetweenRequests::class);
        $this->expectExceptionMessageMatches('/readonly.*ResetInterface.*SafeToKeepBetweenRequests.*ajajaj_state_guard/s');

        $this->process($this->containerWith(StatefulSubject::class));
    }

    /**
     * The production image installs without dev packages, so a class whose parent lives in
     * one cannot even be loaded there. Doctrine's `Fixture` is the real case: autowiring
     * still registers every fixture, and loading it from this pass failed the image build.
     */
    #[Test]
    public function it_ignores_a_class_whose_parent_is_not_installed(): void
    {
        $this->withClassWhoseParentIsMissing(function (string $class): void {
            $this->process($this->containerWith($class));
        });

        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function it_goes_on_checking_the_other_services_past_a_class_it_cannot_load(): void
    {
        $this->withClassWhoseParentIsMissing(function (string $class): void {
            $container = new ContainerBuilder();
            $container->register('ajajaj.test.orphan', $class)->setPublic(true);
            $container->register('ajajaj.test.subject', StatefulSubject::class)->setPublic(true);

            try {
                $this->process($container);
                self::fail('Expected the pass to refuse the stateful service.');
            } catch (StateKeptBetweenRequests $refusal) {
                self::assertStringContainsString('ajajaj.test.subject', $refusal->getMessage());
                self::assertStringNotContainsString('ajajaj.test.orphan', $refusal->getMessage());
            }
        });
    }

    /**
     * The class exists only for the duration of the callback, through an autoloader that
     * reads a throwaway file. A checked-in class extending something absent would be
     * reported by every analyser that scans `tests/`.
     *
     * @param callable(string): void $run
     */
    private function withClassWhoseParentIsMissing(callable $run): void
    {
        $shortName = 'OrphanedFromItsParent' . \bin2hex(\random_bytes(4));
        $class = 'Ajajaj\\Tests\\Worker\\' . $shortName;
        $file = \sys_get_temp_dir() . '/' . $shortName . '.php';
        $source = '<?php namespace Ajajaj\\Tests\\Worker; class ' . $shortName . ' extends NoSuchParentAnywhere {}';

        if (\file_put_contents($file, $source) === false) {
            throw new \RuntimeException(\sprintf('Cannot write %s for the test class.', $file));
        }

        $loader = static function (string $name) use ($class, $file): void {
            if ($name === $class) {
                require $file;
            }
        };
        \spl_autoload_register($loader);

        try {
            $run($class);
        } finally {
            \spl_autoload_unregister($loader);
            \unlink($file);
        }
    }

    #[Test]
    public function it_names_every_offender_rather_than_only_the_first(): void
    {
        $container = $this->containerWith(StatefulSubject::class);
        $container->register('ajajaj.test.other', AnotherStatefulSubject::class)->setPublic(true);

        try {
            $this->process($container);
            self::fail('Expected the pass to refuse both services.');
        } catch (StateKeptBetweenRequests $refusal) {
            self::assertStringContainsString('ajajaj.test.subject', $refusal->getMessage());
            self::assertStringContainsString('ajajaj.test.other', $refusal->getMessage());
        }
    }
}

class StatefulSubject
{
    /** @var array<string, string>|null */
    public ?array $memoised = null;
}

class AnotherStatefulSubject
{
    public ?string $lastSeen = null;
}

readonly class ReadonlySubject
{
    public function __construct(public string $configured = 'cs') {}
}

class ResettableSubject implements ResetInterface
{
    /** @var array<string, string>|null */
    private ?array $memoised = null;

    /**
     * @return array<string, string>
     */
    public function memoised(): array
    {
        return $this->memoised ??= ['cs' => 'cs'];
    }

    public function reset(): void
    {
        $this->memoised = null;
    }
}

readonly class ResettableDecoratorSubject implements ResetInterface
{
    public function __construct(private ResetInterface $inner) {}

    public function reset(): void
    {
        $this->inner->reset();
    }
}

class StatefulDecoratorSubject implements ResetInterface
{
    public ?string $lastSeen = null;

    public function __construct(private readonly ResetInterface $inner) {}

    public function reset(): void
    {
        $this->lastSeen = null;
        $this->inner->reset();
    }
}

#[SafeToKeepBetweenRequests(because: 'a test fixture standing in for a build-derived cache')]
class SafeClassWithReasonSubject
{
    /** @var array<string, string> */
    public array $memoised = [];
}

#[SafeToKeepBetweenRequests]
class SafeClassSubject
{
    public ?string $keptOnInstance = null;

    public static ?string $keptOnClass = null;
}

class ChildOfSafeClassSubject extends SafeClassSubject {}

class ParentWithState
{
    public ?string $inherited = null;
}

/**
 * Stands in for a vendor base class: `\Exception` declares mutable properties outside
 * `Ajajaj\`, protected and private. `\ArrayObject` has none that reflection can see.
 */
class ExtendsVendorState extends \Exception {}

class ChildOfStatefulSubject extends ParentWithState {}

class ParentWithPrivateState
{
    /** @var array<string, string>|null */
    private ?array $privatelyInherited = null;

    /**
     * @return array<string, string>
     */
    public function remembered(): array
    {
        return $this->privatelyInherited ??= ['cs' => 'cs'];
    }
}

class ChildOfPrivatelyStatefulSubject extends ParentWithPrivateState {}

class MiddleWithoutState extends ParentWithPrivateState {}

class GrandchildOfPrivatelyStatefulSubject extends MiddleWithoutState {}

class ParentWithPrivateReadonlyState
{
    public function __construct(private readonly string $configured = 'cs') {}

    public function configured(): string
    {
        return $this->configured;
    }
}

class ChildOfPrivateReadonlySubject extends ParentWithPrivateReadonlyState {}

class StaticallyStatefulSubject
{
    public static ?string $rememberedByClass = null;
}

class ParentWithPrivateStaticState
{
    private static int $calls = 0;

    public function count(): int
    {
        return ++self::$calls;
    }
}

class ChildOfStaticallyStatefulParent extends ParentWithPrivateStaticState {}

class StaticAndInstanceSubject
{
    public ?string $perInstance = null;

    public static ?string $perClass = null;
}

class ResettableStaticSubject implements ResetInterface
{
    public static ?string $cleared = null;

    public function reset(): void
    {
        self::$cleared = null;
    }
}

class SafeStateSubject
{
    #[SafeToKeepBetweenRequests]
    public ?string $safeOnInstance = null;

    #[SafeToKeepBetweenRequests]
    public static ?string $safeOnClass = null;
}

class ParentWithSafeState
{
    #[SafeToKeepBetweenRequests]
    private ?string $safeInParent = null;

    public function kept(): string
    {
        return $this->safeInParent ??= 'cs';
    }
}

class ChildOfSafeStateParent extends ParentWithSafeState {}

class PromotedSafeSubject
{
    public function __construct(
        #[SafeToKeepBetweenRequests]
        public string $compiledOnce = 'cs',
    ) {}
}

class PartlyMarkedSubject
{
    #[SafeToKeepBetweenRequests]
    public ?string $markedOne = null;

    public ?string $leftUnmarked = null;
}
