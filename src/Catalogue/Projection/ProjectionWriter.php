<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Projection;

/**
 * Receives resolved values so that whatever filters can filter on them.
 *
 * **A projection is fed, not shared**, and that is the decision this interface encodes.
 * The alternative — one table every source reads — sounds simpler and is not: an OpenSearch
 * source would have to read PostgreSQL to answer a query it exists to answer without it,
 * and a Redis one wants sorted-set members that no table is. So the storage belongs to
 * whoever filters, and only the value plus its coordinates crosses this seam
 * (docs/projection.md).
 *
 * What a writer does with a `ProjectedValue` is entirely its own business: a row per value,
 * a document per variant, a member per coordinate. The contract is what it was told, never
 * where it put it.
 *
 * A source that filters on resolved values pairs with a writer; `DoctrineProductSource`
 * with `DoctrineProjectionWriter`. Two writers feeding two engines from the same resolver
 * must produce the same answers, and will differ first on rounding or on coordinate
 * canonicalisation — worth a shared conformance suite rather than discovering it from a
 * customer.
 */
interface ProjectionWriter
{
    /**
     * Replaces everything projected for these variants with exactly these values.
     *
     * Replace rather than upsert, because the set of coordinates is itself an answer: a
     * variant that stops being priced in EUR must *lose* its EUR row, and an upsert would
     * leave the old value in place to be filtered on forever. Absence is how a projection
     * says "the resolver has nothing to say here" — a variant in an unpriced currency
     * raises `PriceNotAvailable`, no row is written, and a filter correctly excludes it
     * rather than matching it at zero.
     *
     * Scoped to the named variants rather than being a global truncate, so re-projecting
     * one variant after a price change does not empty the catalogue in between.
     *
     * @param list<string>         $variantIds the variants whose projection is being replaced
     * @param list<ProjectedValue> $values     may be empty, which clears them
     */
    public function replace(array $variantIds, array $values): void;
}
