<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Projection;

use Ajajaj\Catalogue\Entity\ProductVariant;

/**
 * Walks variants, asks the resolvers, and hands the answers to a writer.
 *
 * The middle of the three-part division: resolvers are the authority on a value, a projector
 * moves it, and a source filters on what it was fed. Keeping the walk here — rather than
 * having resolvers push or sources pull — is what stops a resolver ever needing to know
 * which engine is asking (docs/projection.md).
 *
 * P0 projects synchronously, in the transaction of the write that caused it. That is not a
 * shortcut to be undone: an incremental, batched, resumable projector is a *different
 * implementation of this interface*, and it becomes necessary at the same moment the
 * coordinate product does — when a price-list edit or a VAT change touches arbitrarily many
 * variants, rather than a variant write touching one.
 */
interface Projector
{
    /**
     * @param iterable<ProductVariant> $variants
     */
    public function project(iterable $variants): void;

    /**
     * Rebuilds the whole catalogue's projection.
     *
     * Needed because replacing a resolver implementation invalidates every projected value
     * at once, and that is a deployment step rather than something a write triggers. It is
     * also the repair path: a projection is derived data, so being able to rebuild it from
     * the authorities is what keeps a bug in the invalidation from being permanent.
     */
    public function projectAll(): void;
}
