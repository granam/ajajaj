<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Pipeline;

use Ajajaj\Pipeline\HookOrderResolver;
use Ajajaj\Pipeline\PipelineContext;
use Ajajaj\Pipeline\PipelineHook;
use Ajajaj\Pipeline\PipelineStage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class HookOrderResolverTest extends TestCase
{
    /**
     * @param list<string> $after
     * @param list<string> $before
     */
    private function hook(string $name, array $after = [], array $before = []): PipelineHook
    {
        return new class($name, $after, $before) implements PipelineHook {
            /**
             * @param list<string> $after
             * @param list<string> $before
             */
            public function __construct(
                private string $name,
                private array $after,
                private array $before,
            ) {
            }

            public function stage(): PipelineStage
            {
                return PipelineStage::Resolve;
            }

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

            public function isDeterministic(): bool
            {
                return true;
            }

            public function handle(PipelineContext $context): void
            {
            }
        };
    }

    /**
     * @param list<PipelineHook> $hooks
     *
     * @return list<string>
     */
    private function orderedNames(array $hooks): array
    {
        return \array_map(
            static fn (PipelineHook $hook): string => $hook->name(),
            (new HookOrderResolver())->order($hooks),
        );
    }

    #[Test]
    public function it_places_a_hook_after_the_one_it_names(): void
    {
        $names = $this->orderedNames([
            $this->hook('render_price', after: ['resolve_price']),
            $this->hook('resolve_price'),
        ]);

        self::assertSame(['resolve_price', 'render_price'], $names);
    }

    #[Test]
    public function it_places_a_hook_before_the_one_it_names(): void
    {
        $names = $this->orderedNames([
            $this->hook('resolve_price'),
            $this->hook('customer_group', before: ['resolve_price']),
        ]);

        self::assertSame(['customer_group', 'resolve_price'], $names);
    }

    /**
     * A constraint pointing at a plugin nobody installed is an ordinary configuration, not
     * a fault — otherwise every optional dependency would need a conditional registration.
     */
    #[Test]
    public function it_ignores_a_constraint_naming_a_hook_that_is_not_installed(): void
    {
        $names = $this->orderedNames([
            $this->hook('resolve_price', after: ['some_uninstalled_plugin']),
        ]);

        self::assertSame(['resolve_price'], $names);
    }

    /**
     * Stability matters more than it looks: an unstable sort would let the same compiled
     * hook set produce different orders between runs, so a "deterministic" pipeline would
     * emit different responses for identical input.
     */
    #[Test]
    public function unconstrained_hooks_keep_their_declaration_order(): void
    {
        $names = $this->orderedNames([
            $this->hook('first'),
            $this->hook('second'),
            $this->hook('third'),
        ]);

        self::assertSame(['first', 'second', 'third'], $names);
    }

    #[Test]
    public function it_resolves_a_chain_of_constraints(): void
    {
        $names = $this->orderedNames([
            $this->hook('render', after: ['fetch']),
            $this->hook('fetch', after: ['build']),
            $this->hook('build'),
        ]);

        self::assertSame(['build', 'fetch', 'render'], $names);
    }

    /**
     * The failure this design must not have: ordering that cannot be satisfied has to stop
     * the build, naming the hooks, rather than quietly falling back to declaration order
     * and serving pages whose listeners ran in the wrong sequence.
     */
    #[Test]
    public function a_cycle_is_refused_and_names_the_hooks_involved(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/cycle/');
        $this->expectExceptionMessageMatches('/price/');

        $this->orderedNames([
            $this->hook('price', after: ['stock']),
            $this->hook('stock', after: ['price']),
        ]);
    }

    #[Test]
    public function a_hook_ordered_against_itself_is_a_cycle(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/cycle/');

        $this->orderedNames([$this->hook('price', after: ['price'])]);
    }

    /**
     * Names are the graph's identifiers, so a duplicate silently drops one hook's
     * constraints. Better to refuse than to run a graph missing half an edge set.
     */
    #[Test]
    public function two_hooks_with_the_same_name_are_refused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/named "price"/');

        $this->orderedNames([$this->hook('price'), $this->hook('price')]);
    }
}
