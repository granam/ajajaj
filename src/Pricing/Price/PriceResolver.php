<?php

declare(strict_types=1);

namespace Ajajaj\Pricing\Price;

use Ajajaj\Catalogue\Entity\ProductVariant;
use Ajajaj\Pricing\Price\Exceptions\PriceNotAvailable;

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
     * **Every variant handed in must be answered.** This is the batched form of resolve(),
     * so it inherits its answer to an unpriceable variant: throw PriceNotAvailable, never
     * omit the key. A caller may then index the result directly, which is what makes the
     * batching free rather than a shape every consumer has to defend against.
     *
     * Note the contrast with {@see ResolvesAcrossContexts::resolveAcross()}, where a missing
     * key is ordinary and documented. That method varies the *context*, so absence names a
     * coordinate — "this variant has no price in this currency", a fact a projection stores
     * as a row that is not there. This one varies the *subject* at one fixed context, and a
     * missing variant names no coordinate: it is indistinguishable from a resolver that
     * dropped one, so there is nothing for a caller to record or report.
     *
     * The cost is accepted rather than overlooked: a batch that meets one unpriceable
     * variant loses the whole page. That is the same all-or-nothing the 406 already gives a
     * client asking for a currency this shop does not price in, and keeping it means "a
     * product that cannot be priced cannot be sold" stays true of a page as well as of one
     * product.
     *
     * @param iterable<ProductVariant> $variants
     *
     * @return iterable<string, ResolvedPrice> keyed by variant id, one entry per variant
     *
     * @throws PriceNotAvailable when any variant has no price in this context
     */
    public function resolveMany(iterable $variants, PriceContext $context): iterable;
}
