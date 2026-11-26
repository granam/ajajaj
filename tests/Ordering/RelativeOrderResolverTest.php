<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Ordering;

use Ajajaj\Ordering\RelativelyOrdered;
use Ajajaj\Ordering\RelativeOrderResolver;
use Ajajaj\Ordering\UnknownTargetPolicy;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The sort's own guarantees, tested through the generic vocabulary rather than through
 * either mechanism that uses it. HookOrderResolverTest still covers the pipeline's side, and
 * OrderedDecoratorPassTest the container's; what is here is what neither can express — most
 * of all that the two answers to an unknown target are both deliberate.
 */
class RelativeOrderResolverTest extends TestCase
{
    /**
     * @param list<string> $after
     * @param list<string> $before
     */
    private function member(string $name, array $after = [], array $before = []): RelativelyOrdered
    {
        return new readonly class ($name, $after, $before) implements RelativelyOrdered {
            /**
             * @param list<string> $after
             * @param list<string> $before
             */
            public function __construct(
                private string $name,
                private array $after,
                private array $before,
            ) {}

            public function name(): string
            {
                return $this->name;
            }

            public function after(): array
            {
                return $this->after;
            }

            public function before(): array
            {
                return $this->before;
            }

            public function describe(): string
            {
                return \sprintf('the member "%s"', $this->name);
            }
        };
    }

    /**
     * @param list<RelativelyOrdered> $members
     *
     * @return list<string>
     */
    private function orderedNames(array $members, UnknownTargetPolicy $unknownTargetPolicy = UnknownTargetPolicy::Refuse): array
    {
        return \array_map(
            static fn(RelativelyOrdered $member): string => $member->name(),
            new RelativeOrderResolver($unknownTargetPolicy, 'Members')->order($members),
        );
    }

    #[Test]
    public function it_places_a_member_after_the_one_it_names(): void
    {
        self::assertSame(['resolve', 'render'], $this->orderedNames([
            $this->member('render', after: ['resolve']),
            $this->member('resolve'),
        ]));
    }

    #[Test]
    public function it_places_a_member_before_the_one_it_names(): void
    {
        self::assertSame(['render', 'resolve'], $this->orderedNames([
            $this->member('resolve'),
            $this->member('render', before: ['resolve']),
        ]));
    }

    /**
     * The property that makes a deterministic pipeline deterministic: an unstable sort would
     * let one compiled set produce different orders between runs.
     */
    #[Test]
    public function unconstrained_members_keep_their_declaration_order(): void
    {
        self::assertSame(['first', 'second', 'third'], $this->orderedNames([
            $this->member('first'),
            $this->member('second'),
            $this->member('third'),
        ]));
    }

    /**
     * Refuse is what docs/listener-ordering.md asks for and what Vendure gets wrong: a typo
     * in `after` degrading to arbitrary order, with no error anywhere.
     */
    #[Test]
    public function an_unknown_target_is_refused_when_the_caller_asks_for_that(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/nothing is named "typo"/');

        $this->orderedNames([$this->member('render', after: ['typo'])]);
    }

    /**
     * The message has to name what *does* exist, because the whole failure is that the author
     * believed a name was there. A message saying only that "typo" is unknown leaves them
     * guessing at the spelling they meant.
     */
    #[Test]
    public function refusing_an_unknown_target_lists_the_names_that_exist(): void
    {
        $this->expectExceptionMessageMatches('/Known names: render, resolve\./');

        $this->orderedNames([
            $this->member('render', after: ['typo']),
            $this->member('resolve'),
        ]);
    }

    /**
     * The opposite answer, and equally deliberate: for pipeline hooks an absent name is an
     * uninstalled plugin, so the constraint simply has nothing left to constrain.
     */
    #[Test]
    public function an_unknown_target_is_ignored_when_the_caller_asks_for_that(): void
    {
        self::assertSame(['render'], $this->orderedNames(
            [$this->member('render', after: ['not_installed'])],
            UnknownTargetPolicy::Ignore,
        ));
    }

    #[Test]
    public function a_cycle_is_refused_and_names_the_members_involved(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/cycle/');
        $this->expectExceptionMessageMatches('/price/');

        $this->orderedNames([
            $this->member('price', after: ['stock']),
            $this->member('stock', after: ['price']),
        ]);
    }

    /**
     * A three-node cycle is the case Vendure's reciprocal-pair check misses, and the one that
     * runs until the stack overflows rather than failing.
     */
    #[Test]
    public function a_cycle_through_three_members_is_refused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/cycle/');

        $this->orderedNames([
            $this->member('a', after: ['c']),
            $this->member('b', after: ['a']),
            $this->member('c', after: ['b']),
        ]);
    }

    #[Test]
    public function two_members_with_the_same_name_are_refused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/named "price"/');

        $this->orderedNames([$this->member('price'), $this->member('price')]);
    }

    /**
     * A resolver shared by two mechanisms cannot name one of them in its errors: "ordered in
     * a cycle" without a subject leaves a reader unsure which graph to go and look at.
     */
    #[Test]
    public function a_failure_names_the_mechanism_that_failed(): void
    {
        $this->expectExceptionMessageMatches('/^Decorators of "x"/');

        new RelativeOrderResolver(UnknownTargetPolicy::Refuse, 'Decorators of "x"')->order([
            $this->member('one', after: ['one']),
        ]);
    }
}
