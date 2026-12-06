# Decorate the price resolver

Every price the shop shows (catalogue, cart, feed, invoice) comes from one service,
`ajajaj.pricing.price_resolver`, through the `PriceResolver` interface. To change prices
everywhere at once, decorate that service. This guide rounds every price to whole crowns.

## Write the decorator

<!-- snippet: tests/Docs/Example/Pricing/WholeUnitPriceResolver.php -->
```php
<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Docs\Example\Pricing;

use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\ProductVariant;
use Ajajaj\Pricing\Price\PriceBasis;
use Ajajaj\Pricing\Price\PriceContext;
use Ajajaj\Pricing\Price\PriceResolver;
use Ajajaj\Pricing\Price\ResolvedPrice;

readonly class WholeUnitPriceResolver implements PriceResolver
{
    public function __construct(
        private PriceResolver $inner,
        private int $minorUnitsPerWholeUnit = 100,
    ) {}

    public function resolve(ProductVariant $variant, PriceContext $context): ResolvedPrice
    {
        return $this->rounded($this->inner->resolve($variant, $context));
    }

    public function resolveMany(iterable $variants, PriceContext $context): iterable
    {
        foreach ($this->inner->resolveMany($variants, $context) as $variantId => $price) {
            yield $variantId => $this->rounded($price);
        }
    }

    private function rounded(ResolvedPrice $price): ResolvedPrice
    {
        $gross = $this->toWholeUnits($price->gross);

        return new ResolvedPrice(
            gross: $gross,
            net: new Money((int) \round($gross->amount / (1 + $price->taxRate / 100)), $gross->currency),
            taxRate: $price->taxRate,
            basis: PriceBasis::Gross,
            originalGross: $price->originalGross === null ? null : $this->toWholeUnits($price->originalGross),
            validUntil: $price->validUntil,
        );
    }

    private function toWholeUnits(Money $money): Money
    {
        return new Money(
            (int) \round($money->amount / $this->minorUnitsPerWholeUnit) * $this->minorUnitsPerWholeUnit,
            $money->currency,
        );
    }
}
```

What the interface holds you to:

- **`resolveMany()` answers every variant it is given.** A listing page prices a whole page in one
  call and indexes the result by variant id, so a missing key is not "no price", it is a broken
  page. A variant that cannot be priced throws `PriceNotAvailable`, as `resolve()` does. Passing
  the inner resolver's batch through, as here, keeps both its batching and that promise.
- **Amounts are minor units** (haléře, cents), and `ResolvedPrice` says which side is exact. This
  decorator makes the gross exact and derives the net from it, so it reports `PriceBasis::Gross`
  whatever the inner resolver said.
- **It is stateless and `readonly`**, because the kernel stays resident between requests.

## Register it

<!-- snippet: tests/Docs/Example/Pricing/services.yaml -->
```yaml
services:
    app.pricing.whole_unit_price_resolver:
        class: Ajajaj\Tests\Docs\Example\Pricing\WholeUnitPriceResolver
        decorates: ajajaj.pricing.price_resolver
        arguments:
            $inner: '@.inner'
        tags:
            - { name: ajajaj.ordering.decorator, decorator: whole_unit_prices }
```

The `ajajaj.ordering.decorator` tag names this decorator, so another one can declare
`after: [ whole_unit_prices ]` or `before: [ … ]` and be placed relative to it. Never set
`decoration_priority` yourself: the build computes it from those names, and fails when two
constraints contradict each other.

## Know what it does not change

**Price filters and price sorting read a projection, not the resolver.** The projection stores
what the resolver answered, one row per variant and currency, and is refreshed when a variant is
written. Two consequences:

- Rows written before your decorator was installed keep the old prices until each variant is
  written again; core has no command yet that re-projects the whole catalogue. The price a
  client *sees* is always resolved fresh, so only filtering and sorting are affected.
- The projection is keyed by currency only. A decorator whose answer depends on anything else in
  `PriceContext`, such as the customer group, gives a price the filters cannot see. Rounding
  depends only on the inner price, which is why it makes a safe example.
