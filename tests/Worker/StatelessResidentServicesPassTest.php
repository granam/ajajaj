<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Worker;

use Ajajaj\Worker\StatefulResidentService;
use Ajajaj\Worker\StatelessResidentServicesPass;
use Ajajaj\Worker\StatelessService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The pass is what carries the worker-mode rule for a shop built on this core, so it is
 * tested against a container built here rather than through the application's own. The
 * application container proves only that today's services pass; these prove the rule still
 * refuses what it is meant to refuse.
 */
final class StatelessResidentServicesPassTest extends TestCase
{
    private function containerWith(string $class): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register('ajajaj.test.subject', $class)->setPublic(true);

        return $container;
    }

    private function process(ContainerBuilder $container): void
    {
        (new StatelessResidentServicesPass())->process($container);
    }

    #[Test]
    public function it_refuses_a_shared_service_holding_mutable_state(): void
    {
        $this->expectException(StatefulResidentService::class);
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
        $this->process($this->containerWith(ResettableSubject::class));

        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function it_accepts_state_declared_as_derived_from_the_build(): void
    {
        $this->process($this->containerWith(DeclaredStatelessSubject::class));

        $this->expectNotToPerformAssertions();
    }

    /**
     * A new instance per injection cannot carry anything between requests, so the whole
     * concern is absent and the rule must not invent one.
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

        $this->expectException(StatefulResidentService::class);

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

        $this->expectException(StatefulResidentService::class);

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

        $this->expectException(StatefulResidentService::class);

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

        $this->expectException(StatefulResidentService::class);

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

        $this->expectException(StatefulResidentService::class);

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

        $this->expectException(StatefulResidentService::class);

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

        $this->expectException(StatefulResidentService::class);
        $this->expectExceptionMessageMatches('/inherited/');
        $this->expectExceptionMessageMatches('/ParentWithState/');

        $this->process($container);
    }

    /**
     * A vendor base class is not ours to make readonly or resettable, so demanding it would
     * leave a downstream shop unable to build with an ordinary library class. Doctrine's
     * `AbstractFixture` is the real case: it declares `$referenceRepository`, and every
     * fixture in this project inherits it.
     */
    #[Test]
    public function it_ignores_state_inherited_from_outside_the_core(): void
    {
        $this->process($this->containerWith(ExtendsVendorState::class));

        $this->expectNotToPerformAssertions();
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
            } catch (StatefulResidentService $refusal) {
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
        } catch (StatefulResidentService $refusal) {
            self::assertStringContainsString('ajajaj.test.subject', $refusal->getMessage());
            self::assertStringContainsString('ajajaj.test.other', $refusal->getMessage());
        }
    }
}

final class StatefulSubject
{
    /** @var array<string, string>|null */
    public ?array $memoised = null;
}

final class AnotherStatefulSubject
{
    public ?string $lastSeen = null;
}

final readonly class ReadonlySubject
{
    public function __construct(public string $configured = 'cs') {}
}

final class ResettableSubject implements ResetInterface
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

#[StatelessService(because: 'a test fixture standing in for a build-derived cache')]
final class DeclaredStatelessSubject
{
    /** @var array<string, string> */
    public array $memoised = [];
}

class ParentWithState
{
    public ?string $inherited = null;
}

/**
 * Stands in for a vendor base class: `ArrayObject` declares its own mutable state outside
 * `Ajajaj\`, which is what makes it the right shape for this test.
 *
 * @extends \ArrayObject<string, string>
 */
final class ExtendsVendorState extends \ArrayObject {}

final class ChildOfStatefulSubject extends ParentWithState {}
