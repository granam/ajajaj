<?php

declare(strict_types=1);

namespace Ajajaj\Pipeline;

use Ajajaj\Ordering\RelativeOrderResolver;
use Ajajaj\Ordering\UnknownTargetPolicy;

/**
 * Orders the pipeline's hooks by their own after/before constraints.
 *
 * The sort itself is Ajajaj\Ordering\RelativeOrderResolver, shared with service decoration,
 * which orders relatively for the same reasons and would otherwise need a second copy of the
 * cycle detection docs/listener-ordering.md calls load-bearing.
 *
 * What stays here is the one choice that is the pipeline's and not the sort's: a constraint
 * naming a hook that is not installed is *ignored*. That is the documented case for hooks —
 * ordering against a plugin someone chose not to install is a normal configuration — and it
 * is the opposite of what decorators do, which is why the sort asks rather than assumes.
 */
readonly class HookOrderResolver
{
    private RelativeOrderResolver $resolver;

    public function __construct()
    {
        $this->resolver = new RelativeOrderResolver(UnknownTargetPolicy::Ignore, 'Pipeline hooks');
    }

    /**
     * @param list<PipelineHook> $hooks
     *
     * @return list<PipelineHook>
     */
    public function order(array $hooks): array
    {
        $ordered = $this->resolver->order(
            \array_map(static fn(PipelineHook $hook): OrderedHook => new OrderedHook($hook), $hooks),
        );

        return \array_map(static function (object $member): PipelineHook {
            \assert($member instanceof OrderedHook);

            return $member->hook;
        }, $ordered);
    }
}
