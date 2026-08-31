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
    ) {}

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

            $this->handleKeepingPageMembership($hook, $stage, $context);
        }
    }

    /**
     * Runs one hook, refusing a Render hook that changed which resources are on the page.
     *
     * Checked per hook rather than once after the stage, because that is the difference
     * between naming the plugin at fault and telling the reader to bisect the hook list —
     * and a page is assembled from any number of them. The same reason ResolvingProjector
     * names the resolver that returned nothing for a variant it was handed.
     *
     * Only Render is guarded, and only for cardinality. The earlier stages are *supposed*
     * to change what the page will contain — that is what Resolve and Build are for — and
     * they do it before the source computes the cursor and the total, so the answer stays
     * consistent by construction. Render is the one stage running after those numbers are
     * already fixed.
     */
    private function handleKeepingPageMembership(
        PipelineHook $hook,
        PipelineStage $stage,
        PipelineContext $context,
    ): void {
        if ($stage !== PipelineStage::Render) {
            $hook->handle($context);

            return;
        }

        $handedIn = \count($context->resources());

        $hook->handle($context);

        $leftBehind = \count($context->resources());

        if ($leftBehind !== $handedIn) {
            throw RenderChangedPageMembership::from($hook->name(), $handedIn, $leftBehind);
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
                static fn(PipelineHook $hook): bool => $hook->stage() === $stage,
            )),
        );
    }
}
