<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Projection;

/**
 * Which context a projected value belongs to, as data a storage engine can key on.
 *
 * Dimensions are rows here, not columns. That is Medusa's shape — `PriceRule` is
 * `(attribute: text, value: text, …)` — and it was the only design in the six-core survey
 * where adding a pricing dimension needs no schema change; renaming one is an `UPDATE` of
 * string values. Shopware took the other road, nesting `rule<id>.currency<id>` into fields,
 * and that is precisely what forces its `max_rule_prices` cap to exist.
 *
 * So P0's single currency is one entry, and the eventual customer-group × country product
 * is more entries in the same column. No migration falls out of adding a dimension.
 *
 * **The canonical form is the identity.** Two coordinate sets naming the same dimensions
 * with the same values are the same coordinate however they were built, so the entries are
 * sorted by name before serialising — otherwise `currency=CZK,group=b2b` and
 * `group=b2b,currency=CZK` would be two rows for one value, and a projector re-run would
 * append rather than replace.
 */
final readonly class ProjectionCoordinates
{
    /** @var array<string, string> sorted by dimension name */
    private array $dimensions;

    /**
     * @param array<string, string> $dimensions
     */
    public function __construct(array $dimensions = [])
    {
        \ksort($dimensions);

        $this->dimensions = $dimensions;
    }

    /**
     * The empty coordinate: a value that varies with nothing.
     *
     * Availability is this today, and `AvailabilityResolver` takes no context object at
     * all. That is fine for a flag and will not be once stock is per-location — so this is
     * a coordinate like any other rather than a special case, and availability gains
     * dimensions the same way price does, with nothing here changing.
     */
    public static function none(): self
    {
        return new self();
    }

    public static function forCurrency(string $currency): self
    {
        return new self(['currency' => $currency]);
    }

    /**
     * @return array<string, string>
     */
    public function dimensions(): array
    {
        return $this->dimensions;
    }

    /**
     * How long a canonical key may be, matching the column it is stored in.
     *
     * A limit rather than silent truncation: two coordinates truncated to the same prefix
     * would share a storage key, which is the collision this whole method exists to prevent
     * — and a driver error deep inside a flush is no better. Refused here, where the
     * coordinate is built and the offending dimension can be named.
     */
    private const int MAXIMUM_KEY_LENGTH = 255;

    /**
     * The storage key. Stable across processes and releases, because a projection written
     * by yesterday's deploy has to be readable by today's — a serialisation that reordered
     * or re-encoded would silently orphan every existing row rather than fail.
     *
     * **Names and values are percent-encoded, and that is not decoration.** Joining them raw
     * makes `['a' => 'x&b=y']` and `['a' => 'x', 'b' => 'y']` produce the same key, so two
     * genuinely different coordinates share one projection row and each silently answers for
     * the other. Today's only producers cannot contain a separator, which is exactly why this
     * would have gone unnoticed until the first dimension whose value carries punctuation —
     * a customer-group code, a country-plus-region.
     *
     * `rawurlencode()` rather than a hash, because the key stays readable in a database
     * dump and in a failing test, and a hash would trade a diagnosis for a checksum.
     */
    public function canonical(): string
    {
        $parts = [];

        foreach ($this->dimensions as $name => $value) {
            $parts[] = \rawurlencode($name) . '=' . \rawurlencode($value);
        }

        $canonical = \implode('&', $parts);

        if (\strlen($canonical) > self::MAXIMUM_KEY_LENGTH) {
            throw new \LengthException(\sprintf(
                'Coordinates serialise to %d characters, over the %d a projection key may hold: %s',
                \strlen($canonical),
                self::MAXIMUM_KEY_LENGTH,
                $canonical,
            ));
        }

        return $canonical;
    }

    public function equals(self $other): bool
    {
        return $this->canonical() === $other->canonical();
    }
}
