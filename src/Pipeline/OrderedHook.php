<?php

declare(strict_types=1);

namespace Ajajaj\Pipeline;

use Ajajaj\Ordering\RelativelyOrdered;

/**
 * A hook, seen as something the shared sort can order.
 *
 * An adapter rather than PipelineHook extending RelativelyOrdered directly, because the two
 * interfaces answer to different audiences: PipelineHook is what a plugin author implements
 * and its docblocks explain the pipeline, while RelativelyOrdered exists only so one
 * topological sort can serve mechanisms that have nothing else in common. Widening the hook
 * contract would publish the sort's vocabulary to every hook author for no gain to them.
 */
final readonly class OrderedHook implements RelativelyOrdered
{
    public function __construct(public PipelineHook $hook) {}

    public function name(): string
    {
        return $this->hook->name();
    }

    public function after(): array
    {
        return $this->hook->after();
    }

    public function before(): array
    {
        return $this->hook->before();
    }

    public function describe(): string
    {
        return $this->hook::class;
    }
}
