<?php

declare(strict_types=1);

namespace Ajajaj\Pricing\Price;

use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\ProductVariant;
use Ajajaj\Pricing\Exception\PriceNotAvailable;

/**
 * P0 pricing: one gross price per variant, one currency, one VAT rate.
 *
 * That is what a Czech consumer storefront actually is, and it is all today's catalogue
 * needs. Everything the audit says is coming — per-currency prices, customer-group price
 * lists, validity windows, per-country VAT — arrives as a *different implementation of
 * PriceResolver*, not as changes here or to the interface.
 *
 * The customer group, country and date on the context are ignored. Deliberately: the
 * dimensions exist in the contract from the start so callers are written against the real
 * shape, and this implementation simply has nothing to say about them yet.
 */
final readonly class VariantPriceResolver implements PriceResolver
{
    public function __construct(
        private string $defaultCurrency,
        private float $taxRate,
    ) {
    }

    public function resolve(ProductVariant $variant, PriceContext $context): ResolvedPrice
    {
        $gross = $variant->getPrice();

        if ($gross->currency !== $context->currency) {
            // No conversion, on purpose. A rate-converted price (×25.4 → 1187.45 Kč) is
            // not a price any shop would choose to display; multi-currency means an
            // explicit price per currency, which is a later implementation.
            throw new PriceNotAvailable($variant->getSku(), $context->currency);
        }

        return new ResolvedPrice(
            gross: $gross,
            net: $this->netFrom($gross),
            taxRate: $this->taxRate,
            basis: PriceBasis::Gross,
        );
    }

    public function resolveMany(iterable $variants, PriceContext $context): iterable
    {
        foreach ($variants as $variant) {
            yield (string) $variant->getId() => $this->resolve($variant, $context);
        }
    }

    /**
     * Derives net from gross. Gross is the exact figure because it is the one a Czech
     * merchant chooses (399 Kč, not 329.75); net is rounded to minor units and will not
     * always multiply back exactly. That asymmetry is why ResolvedPrice carries the basis.
     */
    private function netFrom(Money $gross): Money
    {
        return new Money(
            (int) \round($gross->amount / (1 + $this->taxRate / 100)),
            $gross->currency,
        );
    }
}
