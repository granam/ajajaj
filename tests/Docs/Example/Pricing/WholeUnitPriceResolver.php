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
