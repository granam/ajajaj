<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Source;

/**
 * A half-open-or-closed interval, for any field that has an order.
 *
 * Designed once for every range filter rather than as a price special case: `createdAt`
 * between two dates, a rating, a weight all want this, and a price-shaped
 * `filterPriceBetween()` would be reinvented badly for each of them.
 *
 * **Bounds are inclusive.** A shopper asking for "up to 500" means 500 is acceptable, and a
 * band boundary rendered as "300–600" has to include both ends or the bands leave gaps that
 * hide products. Exclusive bounds are the surprising choice here even though they compose
 * more neatly, and the surprise would surface as a missing product rather than an error.
 *
 * Either end may be null, which is what makes a min-only or max-only filter expressible
 * without a second vocabulary. Both null is refused: a range that constrains nothing is
 * almost always a client bug — a dropped parameter, a typo in a name — and answering the
 * whole catalogue makes it look like the filter worked.
 */
final readonly class Range
{
    private function __construct(
        public ?int $minimum,
        public ?int $maximum,
    ) {}

    public static function between(?int $minimum, ?int $maximum): self
    {
        if ($minimum === null && $maximum === null) {
            throw new \InvalidArgumentException('A range needs at least one bound.');
        }

        if ($minimum !== null && $maximum !== null && $minimum > $maximum) {
            throw new \InvalidArgumentException(\sprintf(
                'A range cannot start above where it ends: %d is greater than %d.',
                $minimum,
                $maximum,
            ));
        }

        return new self($minimum, $maximum);
    }

    public static function atLeast(int $minimum): self
    {
        return new self($minimum, null);
    }

    public static function atMost(int $maximum): self
    {
        return new self(null, $maximum);
    }
}
