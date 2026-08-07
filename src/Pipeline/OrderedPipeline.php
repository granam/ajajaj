<?php

declare(strict_types=1);

namespace Ajajaj\Pipeline;

/**
 * Runs the hooks of one stage, in resolved order, skipping inactive ones.
 *
 * Ordering is resolved once per stage and memoised. Under worker mode the service is
 * resident, so this is a genuine saving — and it is safe because the ordered sequence
 * depends only on the compiled hook set, never on the request. Activation, which *is*
 * per-request, is checked at call time and deliberately not memoised.
 */
final class OrderedPipeline implements Pipeline
{
    /** @var array<string, list<PipelineHook>> */
    private array $orderedByStage = [];

    /**
     * @param iterable<PipelineHook> $hooks
     */
    public function __construct(
        private readonly iterable $hooks,
        private readonly HookOrderResolver $orderResolver,
        private readonly HookActivation $activation,
    ) {
    }

    public function run(PipelineStage $stage, PipelineContext $context): void
    {
        foreach ($this->orderedFor($stage) as $hook) {
            if (!$this->activation->isActive($hook)) {
                continue;
            }

            // Determinism is recorded for hooks that actually ran. An inactive hook cannot
            // affect the response, so it cannot make it uncacheable either.
            if (!$hook->isDeterministic()) {
                $context->markNonDeterministic();
            }

            $hook->handle($context);
        }
    }

    /**
     * @return list<PipelineHook>
     */
    private function orderedFor(PipelineStage $stage): array
    {
        return $this->orderedByStage[$stage->value] ??= $this->orderResolver->order(
            \array_values(\array_filter(
                \is_array($this->hooks) ? $this->hooks : \iterator_to_array($this->hooks, preserve_keys: false),
                static fn (PipelineHook $hook): bool => $hook->stage() === $stage,
            )),
        );
    }
}
