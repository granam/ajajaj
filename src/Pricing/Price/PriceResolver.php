<?php

declare(strict_types=1);

namespace Ajajaj\Pricing\Price;

use Ajajaj\Catalogue\Entity\ProductVariant;
use Ajajaj\Pricing\Exception\PriceNotAvailable;

/**
 * Turns a variant plus a context into a price. The single seam every consumer of a price
 * goes through — the catalogue API, the cart, a feed, an invoice.
 *
 * Deliberately narrow. Everything the eventual model needs (price lists, quantity tiers,
 * promotion stacking, currency conversion) is an implementation detail *behind* this,
 * not a parameter on it. If a new dimension ever forces this signature to change, the
 * seam was drawn in the wrong place — add it to PriceContext instead.
 *
 * **This is the authority, so a filter must never read the column instead.** The variant's
 * own amount is an input here, not the answer — a source filtering or sorting on it agrees
 * with this resolver only while the P0 implementation is a passthrough, and disagrees
 * silently once price lists or per-currency prices arrive. Filtering by price means
 * materialising what this returns, across the dimensions the context carries; see the
 * filtering rule in CLAUDE.md.
 */
interface PriceResolver
{
    /**
     * @throws PriceNotAvailable when no price exists for this context and none can be
     *                           derived. Deliberately an exception, not null: a product
     *                           that cannot be priced cannot be sold, and silently
     *                           returning null makes that a display bug instead of an
     *                           error.
     */
    public function resolve(ProductVariant $variant, PriceContext $context): ResolvedPrice;

    /**
     * Resolves many at once, because a listing page prices a whole page of products and
     * doing that one variant at a time is how a price lookup becomes N+1. An
     * implementation backed by price lists or an external service needs this to batch.
     *
     * Keys are variant ids rendered as strings, not Uuid objects: PHP array keys cannot be
     * objects, so yielding the Uuid itself makes the result impossible to index — every
     * caller would have to re-walk it to find one price.
     *
     * @param iterable<ProductVariant> $variants
     *
     * @return iterable<string, ResolvedPrice> keyed by variant id
     */
    public function resolveMany(iterable $variants, PriceContext $context): iterable;
}
