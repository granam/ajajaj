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
     * The storage key. Stable across processes and releases, because a projection written
     * by yesterday's deploy has to be readable by today's — a serialisation that reordered
     * or re-encoded would silently orphan every existing row rather than fail.
     */
    public function canonical(): string
    {
        $parts = [];

        foreach ($this->dimensions as $name => $value) {
            $parts[] = $name . '=' . $value;
        }

        return \implode('&', $parts);
    }

    public function equals(self $other): bool
    {
        return $this->canonical() === $other->canonical();
    }
}
