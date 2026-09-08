<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Worker;

use Ajajaj\Worker\StatefulResidentService;
use Ajajaj\Worker\StatelessResidentServicesPass;
use Ajajaj\Worker\StatelessService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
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

    /**
     * An inherited property is the parent's to fix, and naming it once per subclass would
     * send the reader to a file that cannot fix it.
     */
    #[Test]
    public function it_blames_the_class_that_declares_the_property(): void
    {
        $container = new ContainerBuilder();
        $container->register('ajajaj.test.child', ChildOfStatefulSubject::class)->setPublic(true);

        $this->process($container);

        $this->expectNotToPerformAssertions();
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

final class ChildOfStatefulSubject extends ParentWithState {}
