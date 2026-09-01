<?php

declare(strict_types=1);

namespace Ajajaj\Pricing\Price;

use Ajajaj\Catalogue\Entity\ProductVariant;
use Ajajaj\Pricing\Exception\PriceNotAvailable;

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
final readonly class ContextFanOut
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
                    $resolved[$index] = $price;
                }
            } catch (PriceNotAvailable) {
                // A generator that threw cannot be resumed, so the contexts after the throw
                // were never attempted — catching alone would record them as absent, which
                // reads as "not priced here" and is the opposite of true. They have to be
                // re-driven one at a time, so one unpriceable coordinate costs only itself.
                //
                // The context that threw is asked again through `resolve()` and throws again:
                // one wasted call, accepted because a generator does not report how far it
                // got, so there is no way to tell which index to skip.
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
