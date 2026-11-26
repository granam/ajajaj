<?php

declare(strict_types=1);

namespace Ajajaj\Pipeline;

use Ajajaj\Pipeline\Exceptions\RenderChangedPageMembership;
use Ajajaj\Worker\SafeToKeepBetweenRequests;

/**
 * Runs the hooks of one stage, in resolved order, skipping inactive ones.
 *
 * Ordering is resolved once per stage and memoised. Under worker mode the service is
 * resident, so this is a genuine saving — and it is safe because the ordered sequence
 * depends only on the compiled hook set, never on the request. Activation, which *is*
 * per-request, is checked at call time and deliberately not memoised.
 */
#[SafeToKeepBetweenRequests(because: 'the resolved hook order is derived from the compiled service '
    . 'graph, which cannot change while the worker lives')]
class OrderedPipeline implements Pipeline
{
    /** @var array<string, list<PipelineHook>> */
    private array $orderedByStage = [];

    /**
     * @param iterable<PipelineHook> $hooks
     * @param bool $guardPageMembership whether to refuse a Render hook that changed the
     *                                  page's membership. Defaults on in dev and test, off
     *                                  in prod, and AJAJAJ_GUARD_PAGE_MEMBERSHIP overrides
     *                                  it in any of them — see
     *                                  config/packages/pipeline.yaml.
     *
     *                                  Defaults to off because a bool cannot be autowired,
     *                                  so dropping the explicit definition would fall back
     *                                  to this value. Defaulting on looks safer and is not:
     *                                  either default fails loudly, since the guard resolves
     *                                  on under test and removing that wiring fails three
     *                                  tests here. What differs is the *silent* half — on
     *                                  would quietly restore per-hook work to every
     *                                  production read, which is the cost this flag exists
     *                                  to remove, and nothing in production would say so.
     */
    public function __construct(
        private readonly iterable $hooks,
        private readonly HookOrderResolver $orderResolver,
        private readonly HookActivation $activation,
        private readonly bool $guardPageMembership = false,
    ) {}

    public function run(PipelineStage $stage, PipelineContext $context): void
    {
        // Decided once per stage rather than per hook: production skips the guard entirely
        // instead of paying a branch for every hook on the read path, and the hookless case
        // never touches the context at all.
        $guard = $this->guardPageMembership && $stage === PipelineStage::Render;

        foreach ($this->orderedFor($stage) as $hook) {
            if (!$this->activation->isActive($hook)) {
                continue;
            }

            // Determinism is recorded for hooks that actually ran. An inactive hook cannot
            // affect the response, so it cannot make it uncacheable either.
            if (!$hook->isDeterministic()) {
                $context->markNonDeterministic();
            }

            if (!$guard) {
                $hook->handle($context);

                continue;
            }

            $this->handleKeepingPageMembership($hook, $context);
        }
    }

    /**
     * Runs one Render hook, refusing it if it changed which resources are on the page.
     *
     * Checked per hook rather than once after the stage, because that is the difference
     * between naming the plugin at fault and telling the reader to bisect the hook list —
     * and a page is assembled from any number of them. The same reason ResolvingProjector
     * names the resolver that returned nothing for a variant it was handed.
     *
     * Only cardinality is checked. The earlier stages are not guarded at all: they are
     * *supposed* to change what the page will contain — that is what Resolve and Build are
     * for — and they do it before the source computes the cursor and the total, so the
     * answer stays consistent by construction. Render is the one stage running after those
     * numbers are already fixed.
     */
    private function handleKeepingPageMembership(PipelineHook $hook, PipelineContext $context): void
    {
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
