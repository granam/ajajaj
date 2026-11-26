<?php

declare(strict_types=1);

namespace Ajajaj\Pricing\Price;

use Ajajaj\Catalogue\Entity\ProductVariant;
use Ajajaj\Pricing\Price\Exceptions\PriceNotAvailable;

/**
 * Asks a resolver for one variant across many contexts, using the resolver's own transpose
 * when it has one and a loop when it does not.
 *
 * This is what keeps {@see ResolvesAcrossContexts} optional. A caller — the projector —
 * always asks the same question and never branches on which kind of resolver it holds; the
 * branch lives here, once.
 *
 * The loop is the honest fallback rather than a hidden cost: a resolver that cannot batch
 * genuinely costs one call per context, and pretending otherwise by putting the method on
 * the base interface would only move the loop somewhere less visible.
 */
readonly class ContextFanOut
{
    public function __construct(
        private PriceResolver $priceResolver,
    ) {}

    /**
     * A context this resolver cannot price is **omitted**, not reported as null.
     *
     * `PriceNotAvailable` is caught rather than propagated because it is the expected answer
     * here, not a fault: asking for every currency necessarily asks for currencies a variant
     * is not priced in, and each one is a coordinate with no row rather than a failure of
     * the projection. That is the same distinction the exception's own docblock draws —
     * loud when someone asks for *a* price, ordinary when someone asks for *all* of them.
     *
     * @param list<PriceContext> $contexts
     *
     * @return array<int, ResolvedPrice> keyed by the context's index in `$contexts`
     */
    public function across(ProductVariant $variant, array $contexts): array
    {
        if ($this->priceResolver instanceof ResolvesAcrossContexts) {
            $resolved = [];

            // Tolerated here too, not only in the loop below. `resolveAcross()` documents an
            // unpriceable context as *absent from the result*, but an implementation whose
            // `resolve()` throws will naturally spell it the same way in its transpose — and
            // there the throw aborts every remaining context rather than omitting one. That
            // would make a single unpriced currency empty a whole variant's projection.
            //
            // Caught around the iteration rather than inside it because the return is an
            // `iterable`: a generator raises on the `foreach`, so a try inside the body never
            // sees it.
            try {
                foreach ($this->priceResolver->resolveAcross($variant, $contexts) as $index => $price) {
                    // Skipping it would file a broken resolver under absence, which is the
                    // one spelling this class exists to treat as ordinary; carrying it lands
                    // the same bug on the projector, which reads `$contexts[$index]` for the
                    // currency and fatals. Refused by name instead — the call the projector
                    // already makes for a short `resolveMany()`.
                    if (!\array_key_exists($index, $contexts)) {
                        // Rendered with `var_export()` rather than as a number: keying by
                        // currency instead of by position is one of the likelier ways to
                        // break this contract, and `%d` would coerce "CZK" to 0 and report a
                        // position that does exist — telling the author the one thing this
                        // message exists to get right.
                        throw new \LogicException(\sprintf(
                            '%s::resolveAcross() answered at %s, which names none of the %d contexts it was handed; keys are positions in $contexts.',
                            $this->priceResolver::class,
                            \var_export($index, true),
                            \count($contexts),
                        ));
                    }

                    $resolved[$index] = $price;
                }
            } catch (PriceNotAvailable) {
                // A generator that threw cannot be resumed, so the contexts after the throw
                // were never attempted — catching alone would record them as absent, which
                // reads as "not priced here" and is the opposite of true.
                //
                // What the re-drive costs depends on how the transpose was written, and the
                // return type is `iterable` rather than `Generator` so both are allowed. A
                // lazy one has already yielded its answers, so only the throwing context and
                // those after it are re-asked — the throwing one by throwing again, one
                // wasted call that cannot be avoided because a generator does not report how
                // far it got. An eager one has yielded nothing at all, so every context is
                // re-asked and this variant loses the batching entirely, which for a
                // transpose that is one HTTP request is the reason to spell absence by
                // omitting rather than by throwing.
                $resolved = $this->eachRemaining($variant, $contexts, $resolved);
            }

            return $resolved;
        }

        return $this->eachRemaining($variant, $contexts);
    }

    /**
     * Asks for one context at a time, keeping whatever is already answered.
     *
     * Both the resolver without a transpose and the one whose transpose died mid-walk need
     * exactly this, which is why it is one method rather than two loops that would drift.
     *
     * @param list<PriceContext>        $contexts
     * @param array<int, ResolvedPrice> $resolved
     *
     * @return array<int, ResolvedPrice>
     */
    private function eachRemaining(ProductVariant $variant, array $contexts, array $resolved = []): array
    {
        foreach ($contexts as $index => $context) {
            if (\array_key_exists($index, $resolved)) {
                continue;
            }

            try {
                $resolved[$index] = $this->priceResolver->resolve($variant, $context);
            } catch (PriceNotAvailable) {
                continue;
            }
        }

        return $resolved;
    }
}
