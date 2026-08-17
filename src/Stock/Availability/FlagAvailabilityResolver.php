<?php

declare(strict_types=1);

namespace Ajajaj\Stock\Availability;

use Ajajaj\Catalogue\Entity\ProductVariant;

/**
 * P0 stock: a merchant-set flag, and nothing else.
 *
 * That is what the incumbent exposes today — a single "Na skladě" checkbox, no level and no
 * range (docs/shoptet-audit.md) — so it is not a shortcut past what a shop needs, it is
 * parity with what the shop currently has. Real quantities, reservations, multi-warehouse and
 * closeout rules arrive as a *different implementation of AvailabilityResolver* reading the
 * ledger, not as changes here or to the interface.
 *
 * Backorder and pre-order are never returned by this implementation. They exist in the enum
 * so callers are exhaustive from the start; a flag cannot distinguish "none now, more on
 * Tuesday" from "none, and none promised", and inventing that distinction from one boolean
 * would be a guess published as a fact.
 */
final readonly class FlagAvailabilityResolver implements AvailabilityResolver
{
    public function resolve(ProductVariant $variant): Availability
    {
        return $variant->isAvailable()
            ? Availability::InStock
            : Availability::OutOfStock;
    }

    public function resolveMany(iterable $variants): iterable
    {
        foreach ($variants as $variant) {
            yield (string) $variant->getId() => $this->resolve($variant);
        }
    }
}
