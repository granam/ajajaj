<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Ordering;

use Ajajaj\Ordering\OrderedDecoratorPass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

final class OrderedDecoratorPassTest extends TestCase
{
    private const string DECORATED = 'inner.service';

    private function containerWithDecorated(string $decorated = self::DECORATED): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setDefinition($decorated, new Definition(Base::class))->setPublic(true);

        return $container;
    }

    /**
     * @param array<string, mixed> $tagAttributes
     */
    private function addDecorator(
        ContainerBuilder $container,
        string $serviceId,
        array $tagAttributes,
        string $label,
        string $decorated = self::DECORATED,
    ): Definition {
        $definition = new Definition(Wrapper::class, [new Reference('.inner'), $label]);
        $definition->setDecoratedService($decorated);
        $definition->addTag(OrderedDecoratorPass::TAG, $tagAttributes);
        $container->setDefinition($serviceId, $definition);

        return $definition;
    }

    /**
     * Behind a helper taking the id as a parameter, because phpstan-symfony resolves a
     * literal passed to `get()` against the *application's* compiled container — and these
     * services exist only in the throwaway one this test builds.
     */
    private function serviceFrom(ContainerBuilder $container, string $serviceId): object
    {
        return $container->get($serviceId);
    }

    private function priorityOf(ContainerBuilder $container, string $serviceId): int
    {
        $decoration = $container->getDefinition($serviceId)->getDecoratedService();
        self::assertIsArray($decoration);
        self::assertIsInt($decoration[2]);

        return $decoration[2];
    }

    /**
     * The direction, and the reason this test exists at all.
     *
     * `after` is call order — the declaring decorator's work happens after the named one's,
     * so it is the *outer* one. Symfony wraps the highest decoration_priority first, making
     * that one innermost, so the outer decorator must come out with the lower number. Nothing
     * in Symfony's option name says which end is which, so an inverted implementation would
     * look right and silently reverse every chain.
     */
    #[Test]
    public function a_decorator_declaring_after_gets_a_lower_priority_than_its_target(): void
    {
        $container = $this->containerWithDecorated();
        $this->addDecorator($container, 'deco.inner', ['decorator' => 'schema'], 'schema');
        $this->addDecorator(
            $container,
            'deco.outer',
            ['decorator' => 'parameters', 'after' => ['schema']],
            'parameters',
        );

        new OrderedDecoratorPass()->process($container);

        self::assertGreaterThan(
            $this->priorityOf($container, 'deco.outer'),
            $this->priorityOf($container, 'deco.inner'),
        );
    }

    /**
     * The mirror of the test above, and named for the direction so that dropping `before` from
     * what the pass reads fails something that says so.
     *
     * The behaviour was already covered — the resolver folds `after` and `before` into one
     * prerequisite graph, so both are exercised wherever a chain is asserted, and the two
     * resolver suites test the pair directly. Dropping the `before` line from
     * OrderedDecoratorPass::declarationOf() does fail the call-order test below.
     *
     * What it does not do is *say so*: that failure reads as a chain in the wrong order, which
     * has several possible causes, and the direction that stopped being read is not one a
     * reader would guess. This test fails by name instead.
     */
    #[Test]
    public function a_decorator_declaring_before_gets_a_higher_priority_than_its_target(): void
    {
        $container = $this->containerWithDecorated();
        $this->addDecorator($container, 'deco.outer', ['decorator' => 'parameters'], 'parameters');
        $this->addDecorator(
            $container,
            'deco.inner',
            ['decorator' => 'schema', 'before' => ['parameters']],
            'schema',
        );

        new OrderedDecoratorPass()->process($container);

        // `before` is call order: this decorator's work happens first, so it is the innermost —
        // and Symfony wraps the highest decoration_priority first.
        self::assertGreaterThan(
            $this->priorityOf($container, 'deco.outer'),
            $this->priorityOf($container, 'deco.inner'),
        );
    }

    /**
     * The same claim, asserted through the behaviour rather than the numbers — which is what
     * the numbers are for, and the only form that would catch Symfony changing its own
     * convention. `before` is used here so both spellings are covered by a real chain.
     */
    #[Test]
    public function the_emitted_order_is_the_declared_call_order(): void
    {
        $container = $this->containerWithDecorated();
        $this->addDecorator($container, 'deco.parameters', ['decorator' => 'parameters'], 'parameters');
        $this->addDecorator(
            $container,
            'deco.schema',
            ['decorator' => 'schema', 'before' => ['parameters']],
            'schema',
        );

        new OrderedDecoratorPass()->process($container);
        $container->compile();

        $result = $this->serviceFrom($container, self::DECORATED);
        self::assertInstanceOf(Wrapper::class, $result);

        // Innermost first: 'schema' declared it runs before 'parameters', so its work lands
        // first and 'parameters' appends to what it produced.
        self::assertSame(['base', 'schema', 'parameters'], $result->who());
    }

    /**
     * One name written unwrapped, because a single constraint is the common case and the
     * list brackets are noise in it.
     */
    #[Test]
    public function a_single_constraint_may_be_written_as_a_bare_name(): void
    {
        $container = $this->containerWithDecorated();
        $this->addDecorator($container, 'deco.inner', ['decorator' => 'schema'], 'schema');
        $this->addDecorator(
            $container,
            'deco.outer',
            ['decorator' => 'parameters', 'after' => 'schema'],
            'parameters',
        );

        new OrderedDecoratorPass()->process($container);

        self::assertGreaterThan(
            $this->priorityOf($container, 'deco.outer'),
            $this->priorityOf($container, 'deco.inner'),
        );
    }

    /**
     * Decorators of different services are separate graphs, so a name in one is not a target
     * in the other — and each chain is numbered from its own top rather than sharing a
     * counter that would leave gaps nobody asked for.
     */
    #[Test]
    public function decorators_of_different_services_are_ordered_independently(): void
    {
        $container = $this->containerWithDecorated();
        $container->setDefinition('other.service', new Definition(Base::class))->setPublic(true);

        $this->addDecorator($container, 'deco.one', ['decorator' => 'shared_name'], 'one');
        $this->addDecorator(
            $container,
            'deco.two',
            ['decorator' => 'shared_name'],
            'two',
            decorated: 'other.service',
        );

        new OrderedDecoratorPass()->process($container);

        // The same name on both is not a duplicate: neither can order itself against the
        // other, because they never meet in one chain.
        self::assertSame(
            $this->priorityOf($container, 'deco.one'),
            $this->priorityOf($container, 'deco.two'),
        );
    }

    /**
     * An untagged decorator of the same service keeps Symfony's default 0, and every number
     * emitted here is above it — so it ends up outermost rather than in an arbitrary place.
     *
     * Asserted rather than left to chance because it is the one case this mechanism cannot
     * order: a vendor bundle's decorator cannot carry our tag, so the honest guarantee is
     * that it sits at a known end of the chain, not that it is positioned correctly. The
     * emitted numbers stay positive to keep that end predictable.
     */
    #[Test]
    public function an_untagged_decorator_keeps_its_own_priority_and_stays_outermost(): void
    {
        $container = $this->containerWithDecorated();
        $this->addDecorator($container, 'deco.tagged', ['decorator' => 'ours'], 'ours');

        $untagged = new Definition(Wrapper::class, [new Reference('.inner'), 'vendor']);
        $untagged->setDecoratedService(self::DECORATED);
        $container->setDefinition('deco.vendor', $untagged);

        new OrderedDecoratorPass()->process($container);

        self::assertSame(0, $this->priorityOf($container, 'deco.vendor'));
        self::assertGreaterThan(0, $this->priorityOf($container, 'deco.tagged'));
    }

    /**
     * The rule docs/listener-ordering.md calls load-bearing, in the place it matters most: a
     * decorator ordered wrongly can silently discard another's work, so a constraint nobody
     * answers has to stop the build rather than degrade to definition order.
     */
    #[Test]
    public function a_constraint_naming_no_decorator_fails_the_build(): void
    {
        $container = $this->containerWithDecorated();
        $this->addDecorator(
            $container,
            'deco.outer',
            ['decorator' => 'parameters', 'after' => ['typo']],
            'parameters',
        );

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/nothing is named "typo"/');

        new OrderedDecoratorPass()->process($container);
    }

    #[Test]
    public function a_cycle_fails_the_build_naming_the_services(): void
    {
        $container = $this->containerWithDecorated();
        $this->addDecorator($container, 'deco.a', ['decorator' => 'a', 'after' => ['b']], 'a');
        $this->addDecorator($container, 'deco.b', ['decorator' => 'b', 'after' => ['a']], 'b');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/cycle/');
        $this->expectExceptionMessageMatches('/inner\.service/');

        new OrderedDecoratorPass()->process($container);
    }

    /**
     * The tag's only effect is to position a decoration, so carrying it without `decorates`
     * is a statement that cannot be true. Skipping it silently would leave the author's
     * declared position unapplied with nothing to show for it.
     */
    #[Test]
    public function the_tag_without_decorates_fails_the_build(): void
    {
        $container = $this->containerWithDecorated();
        $definition = new Definition(Base::class);
        $definition->addTag(OrderedDecoratorPass::TAG, ['decorator' => 'orphan']);
        $container->setDefinition('deco.orphan', $definition);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/decorates nothing/');

        new OrderedDecoratorPass()->process($container);
    }

    /**
     * A second tag on one definition is a contradiction, not an addition.
     *
     * Both declarations would resolve fine and then be written onto the *same* definition, so
     * the last one silently overwrites the first — and since the two names take part in the
     * graph separately, the survivor can be the one whose constraints put the service at the
     * opposite end of the chain from where its other tag asked. A wrong order with no error
     * is precisely what this mechanism exists to prevent.
     */
    #[Test]
    public function a_service_tagged_twice_fails_the_build(): void
    {
        $container = $this->containerWithDecorated();
        $definition = $this->addDecorator($container, 'deco.dup', ['decorator' => 'first'], 'dup');
        $definition->addTag(OrderedDecoratorPass::TAG, ['decorator' => 'last', 'after' => ['other']]);
        $this->addDecorator($container, 'deco.other', ['decorator' => 'other', 'after' => ['first']], 'other');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/carries the ".*" tag 2 times/');

        new OrderedDecoratorPass()->process($container);
    }

    /**
     * `name` is consumed by Symfony's YAML loader as the tag's own name before this pass sees
     * the attributes, so the decorator's name has to be its own key — and one written as
     * `name:` would silently arrive as no name at all.
     */
    #[Test]
    public function the_tag_without_a_decorator_name_fails_the_build(): void
    {
        $container = $this->containerWithDecorated();
        $this->addDecorator($container, 'deco.nameless', [], 'nameless');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/without a "decorator" attribute/');

        new OrderedDecoratorPass()->process($container);
    }
}

class Base
{
    /**
     * @return list<string>
     */
    public function who(): array
    {
        return ['base'];
    }
}

class Wrapper
{
    public function __construct(private readonly Base|Wrapper $inner, private readonly string $label) {}

    /**
     * @return list<string>
     */
    public function who(): array
    {
        return [...$this->inner->who(), $this->label];
    }
}
