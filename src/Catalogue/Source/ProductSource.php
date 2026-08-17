<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Source;

/**
 * Answers "which products match this?" — and nothing else.
 *
 * Returns identifiers, not entities, so that a possibly-stale index decides *which* products
 * and in *what order*, while every value a client is shown comes from the primary store. It
 * also keeps the seam narrow — a source that returned entities would need to know about
 * hydration, translations and price resolution, and each implementation would get them
 * subtly differently.
 *
 * Identifiers alone are necessary but **not sufficient** for that guarantee, which is the
 * correction worth keeping: an aggregation over a resolved field is also a displayed value.
 * Shopware returns ids and re-reads entities from MySQL, yet its price-filter slider bounds
 * come from a `StatsAggregation` over the indexed cheapest price, rendered straight from the
 * index — so a stale index does show a stale price. Whatever answers `matching()` must
 * therefore never be the origin of a *number* the storefront renders, only of ids and order.
 *
 * Medusa is the shape that holds: its index query forces ids-only down into the SQL, then
 * re-runs the live query with the pricing context attached.
 *
 * No Doctrine type appears in this contract. That is what makes an OpenSearch
 * implementation a new class rather than a rewrite — and it is exactly where Sylius's
 * repositories leak, declaring `createListQueryBuilder(): QueryBuilder` so that nothing
 * but Doctrine can ever satisfy them (docs/data-sources.md).
 */
interface ProductSource
{
    public function matching(Criteria $criteria): ProductMatches;
}
