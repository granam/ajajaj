<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Pricing\Price;

use Ajajaj\Tests\FixedClock;
use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Pricing\Exception\PriceNotAvailable;
use Ajajaj\Pricing\Price\PriceBasis;
use Ajajaj\Pricing\Price\PriceContext;
use Ajajaj\Pricing\Price\VariantPriceResolver;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class VariantPriceResolverTest extends TestCase
{
    private function resolver(): VariantPriceResolver
    {
        return new VariantPriceResolver('CZK', 21.0);
    }

    private function variantPriced(int $amount, string $currency = 'CZK'): \Ajajaj\Catalogue\Entity\ProductVariant
    {
        return (new Product('1560', new Money($amount, $currency), FixedClock::instant()))->getDefaultVariant();
    }

    #[Test]
    public function it_treats_the_stored_price_as_gross(): void
    {
        $price = $this->resolver()->resolve($this->variantPriced(47000), new PriceContext('CZK'));

        self::assertSame(47000, $price->gross->amount);
        self::assertSame(PriceBasis::Gross, $price->basis);
    }

    /**
     * 399.00 Kč at 21% is 329.752… net. Gross is what the merchant chose, so gross stays
     * exact and net is rounded — which is precisely why ResolvedPrice records the basis
     * rather than letting a caller assume one side is authoritative.
     */
    #[Test]
    public function it_derives_net_by_rounding_and_says_which_side_is_exact(): void
    {
        $price = $this->resolver()->resolve($this->variantPriced(39900), new PriceContext('CZK'));

        self::assertSame(39900, $price->gross->amount);
        self::assertSame(32975, $price->net->amount);
        self::assertSame(PriceBasis::Gross, $price->basis);
    }

    /**
     * 100.00 Kč gross becomes 82.64 net, which multiplies back to 99.99 — a haléř lost.
     * Storing net and deriving gross would move that drift onto the number the customer
     * sees, which is why the merchant-chosen side is the one kept exact.
     */
    #[Test]
    public function the_derived_net_does_not_always_multiply_back_to_the_gross(): void
    {
        $price = $this->resolver()->resolve($this->variantPriced(10000), new PriceContext('CZK'));

        self::assertSame(8264, $price->net->amount);
        self::assertSame(9999, (int) \round($price->net->amount * 1.21));
        self::assertSame(10000, $price->gross->amount);
    }

    #[Test]
    public function it_shows_gross_to_consumers_and_net_to_business(): void
    {
        $price = $this->resolver()->resolve($this->variantPriced(47000), new PriceContext('CZK'));

        self::assertSame(47000, $price->forDisplay(taxInclusive: true)->amount);
        self::assertSame($price->net->amount, $price->forDisplay(taxInclusive: false)->amount);
    }

    /**
     * Refusing beats converting: a rate-derived 1187.45 Kč is not a price anyone chose.
     */
    #[Test]
    public function it_refuses_a_currency_it_has_no_price_for(): void
    {
        $this->expectException(PriceNotAvailable::class);

        $this->resolver()->resolve($this->variantPriced(47000), new PriceContext('EUR'));
    }

    #[Test]
    public function it_reports_no_discount_when_nothing_replaced_the_price(): void
    {
        $price = $this->resolver()->resolve($this->variantPriced(47000), new PriceContext('CZK'));

        self::assertFalse($price->isDiscounted());
    }

    /**
     * The dimensions exist in the contract before any implementation honours them, so
     * callers are written against the real shape from the start.
     */
    #[Test]
    public function it_accepts_dimensions_it_does_not_yet_use(): void
    {
        $context = new PriceContext('CZK', customerGroup: 'wholesale', country: 'CZ', at: new \DateTimeImmutable('2027-01-01'));

        $price = $this->resolver()->resolve($this->variantPriced(47000), $context);

        self::assertSame(47000, $price->gross->amount);
    }
}
