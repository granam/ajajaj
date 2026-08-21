<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Projection;

/**
 * The names a projection may carry, and the whole vocabulary a source may filter on.
 *
 * An enum rather than free strings, because these names are the join between three parties
 * that never see each other: the module that projects a value, the source that filters on
 * it, and the API that publishes the filter. A typo in any one of them would produce a
 * filter that silently matches nothing — the projector writing `price.gross` and the source
 * reading `priceGross` is a working deploy with an empty catalogue.
 *
 * The names are the API's own vocabulary rather than a column's, for the reason `Criteria`
 * names fields and not columns: what a client asks for must not depend on which engine
 * answers.
 */
enum ProjectedField: string
{
    /**
     * The resolved gross price in minor units, per currency coordinate.
     *
     * Gross rather than net because the DTO publishes gross with `priceIncludesTax: true`,
     * and a filter that meant the other one would disagree with every number a client can
     * see. Net becomes a second field when B2B makes the two diverge — a new case, not a
     * reinterpretation of this one.
     */
    case PriceGross = 'price.gross';

    /**
     * The resolved availability, as an `Availability` case value.
     *
     * The enum's value, never a boolean: `isSellable()` is true for three of four cases, so
     * projecting sellability would collapse `on_backorder` into `in_stock` and make the
     * distinction the enum exists for unfilterable.
     */
    case Availability = 'availability';

    /**
     * Whether values of this field sort and compare as numbers.
     *
     * A price range is a numeric comparison and an availability filter is an equality on a
     * string; storing both as text would make `47000 < 5000` true. Asked of the field rather
     * than sniffed from the value, so a numeric field that happens to hold a round number is
     * still compared numerically.
     */
    public function isNumeric(): bool
    {
        return match ($this) {
            self::PriceGross => true,
            self::Availability => false,
        };
    }
}
