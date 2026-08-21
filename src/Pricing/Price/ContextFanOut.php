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
        $resolved = [];

        if ($this->priceResolver instanceof ResolvesAcrossContexts) {
            // Tolerated here too, not only in the loop below. `resolveAcross()` documents an
            // unpriceable context as *absent from the result*, but an implementation whose
            // `resolve()` throws will naturally spell it the same way in its transpose — and
            // there the throw aborts every remaining context rather than omitting one. That
            // would make a single unpriced currency empty a whole variant's projection.
            //
            // Caught around the iteration rather than inside it because the return is an
            // `iterable`: a generator raises on the `foreach`, so a try inside the body never
            // sees it. Whatever it yielded before throwing is kept, since those contexts were
            // answered.
            try {
                foreach ($this->priceResolver->resolveAcross($variant, $contexts) as $index => $price) {
                    $resolved[$index] = $price;
                }
            } catch (PriceNotAvailable) {
                // Nothing to do: the contexts already answered stand, and the one that threw
                // has no row, which is what absence means here.
            }

            return $resolved;
        }

        foreach ($contexts as $index => $context) {
            try {
                $resolved[$index] = $this->priceResolver->resolve($variant, $context);
            } catch (PriceNotAvailable) {
                continue;
            }
        }

        return $resolved;
    }
}
