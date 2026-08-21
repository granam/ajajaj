<?php

declare(strict_types=1);

namespace Ajajaj\Pricing\Price;

use Ajajaj\Catalogue\Entity\ProductVariant;

/**
 * The transpose {@see PriceResolver} does not have: **one variant across many contexts**.
 *
 * `resolveMany()` is many-subjects-one-context, which is what a listing page needs. Filling
 * a projection needs the other axis — every currency, every customer group, every window
 * for one variant — and looping contexts around `resolveMany()` is N×M calls into something
 * that may be an HTTP request each.
 *
 * **No core surveyed publishes this, and each built a worse thing in its absence.** Vendure
 * has a `MutableRequestContext` subclass existing only so one context object can be mutated
 * per channel, with a unit test pinning a tax-zone bug that caused; Shopware bypasses its
 * own pricing API entirely to hand-roll the cross-product in raw DBAL; Sylius hides a
 * channel `foreach` inside a `final` class with no seam to change the enumeration; Medusa
 * fans out one call per context carrying a literal "TODO: to be discussed, support batch
 * calculation". Its absence is consistently expensive, which is what makes designing it a
 * conclusion rather than a preference.
 *
 * **A separate interface rather than a third method on `PriceResolver`.** Putting it there
 * would make every implementation answer it — including the supplier-API plugin whose whole
 * difficulty is that it cannot batch, which would implement the transpose as the naive loop
 * and have the interface promise an efficiency that is not there. Separate, an
 * implementation that can genuinely do it says so; one that cannot is driven by
 * {@see ContextFanOut} with nobody misled.
 *
 * Same shape and same reason as `FacetedSource` in docs/data-sources.md: a capability an
 * implementation may satisfy badly belongs in an interface it fails to provide, rather than
 * one it provides wrongly.
 */
interface ResolvesAcrossContexts
{
    /**
     * Keys are the contexts' positions in `$contexts`, not the contexts themselves: an
     * object cannot be an array key, and two contexts can be equal without being identical,
     * so a caller matching answers back to questions by value would pair them wrongly the
     * first time two currencies shared a price.
     *
     * A context that cannot be priced is **absent from the result**, not null — that is how
     * `PriceNotAvailable` is reported in bulk, and it is what makes a missing projection row
     * mean "the resolver has nothing to say" rather than "zero".
     *
     * @param list<PriceContext> $contexts
     *
     * @return iterable<int, ResolvedPrice> keyed by the context's index in `$contexts`
     */
    public function resolveAcross(ProductVariant $variant, array $contexts): iterable;
}
