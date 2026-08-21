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

            foreach ($this->priceResolver->resolveAcross($variant, $contexts) as $index => $price) {
                $resolved[$index] = $price;
            }

            return $resolved;
        }

        $resolved = [];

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
