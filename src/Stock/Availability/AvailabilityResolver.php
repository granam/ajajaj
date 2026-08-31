<?php

declare(strict_types=1);

namespace Ajajaj\Stock\Availability;

use Ajajaj\Catalogue\Entity\ProductVariant;

/**
 * Answers whether a variant can be sold, without saying how much of it there is.
 *
 * The seam the whole stock module hangs from. P0 answers from a flag on the variant; a
 * later implementation answers by summing an append-only ledger, and a plugin could answer
 * from a supplier's API — all without a caller changing, because none of them may return a
 * quantity through this contract.
 *
 * **Quantity is deliberately not here, and this is the load-bearing decision.** Adding
 * `quantity(): int` later is additive; adding it *now* would force this P0 implementation to
 * invent a number it does not have, and every storefront would immediately render it. The
 * count arrives with the ledger (docs/priorities.md P1 item 7) as a *separate* interface, so
 * a caller that only needs sellability never depends on one that can count.
 *
 * Batched by default for the same reason as PriceResolver: resolving per product is N+1
 * against whatever the ledger becomes, and a catalogue page is the common case, not the
 * exception.
 *
 * **This is the authority, so a filter must never read the column instead.**
 * `ProductVariant::$available` is an input here, not the answer — a source filtering on it
 * directly agrees with this resolver only while the flag implementation is in place, and
 * disagrees silently afterwards. Filtering by availability means materialising what this
 * returns; see the filtering rule in CLAUDE.md.
 */
interface AvailabilityResolver
{
    public function resolve(ProductVariant $variant): Availability;

    /**
     * **Every variant handed in must be answered**, and here there is not even a case to
     * argue about: every variant is either sellable or not, so there is no coordinate for an
     * answer to be absent at and no state meaning "unknown" — the enum deliberately has
     * none. A resolver that cannot answer for a variant it was handed is broken, not silent.
     *
     * A short result is therefore refused by its callers rather than tolerated. It has to
     * be: the projector's writer deletes before it writes, so an omitted variant would lose
     * its availability row and vanish from every availability filter, and the presenter
     * would publish a product with no availability at all.
     *
     * @param iterable<ProductVariant> $variants
     *
     * @return iterable<string, Availability> keyed by variant id, one entry per variant
     */
    public function resolveMany(iterable $variants): iterable;
}
