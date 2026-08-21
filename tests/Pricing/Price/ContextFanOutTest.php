<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Pricing\Price;

use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Entity\ProductVariant;
use Ajajaj\Pricing\Exception\PriceNotAvailable;
use Ajajaj\Pricing\Price\ContextFanOut;
use Ajajaj\Pricing\Price\PriceBasis;
use Ajajaj\Pricing\Price\PriceContext;
use Ajajaj\Pricing\Price\PriceResolver;
use Ajajaj\Pricing\Price\ResolvedPrice;
use Ajajaj\Pricing\Price\ResolvesAcrossContexts;
use Ajajaj\Pricing\Price\VariantPriceResolver;
use Ajajaj\Tests\FixedClock;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ContextFanOutTest extends TestCase
{
    private function variant(int $amount = 47000, string $currency = 'CZK'): ProductVariant
    {
        return new Product('1001', new Money($amount, $currency), FixedClock::instant())
            ->getDefaultVariant();
    }

    /**
     * A resolver with no transpose is driven by the loop, and the caller cannot tell. That
     * is what keeps `ResolvesAcrossContexts` optional rather than a method every
     * implementation must invent an answer for.
     */
    #[Test]
    public function a_resolver_without_the_transpose_is_driven_by_a_loop(): void
    {
        $fanOut = new ContextFanOut(new VariantPriceResolver(21.0));

        $resolved = $fanOut->across($this->variant(), [new PriceContext('CZK')]);

        self::assertCount(1, $resolved);
        self::assertSame(47000, $resolved[0]->gross->amount);
    }

    /**
     * A context the resolver cannot price is *absent*, not null — which is what makes a
     * missing projection row mean "the resolver has nothing to say" rather than "zero".
     *
     * `PriceNotAvailable` is loud when someone asks for *a* price and ordinary when someone
     * asks for *all* of them, and this is the second case: enumerating every currency
     * necessarily enumerates ones a variant is not priced in.
     */
    #[Test]
    public function an_unpriceable_context_is_omitted_rather_than_null(): void
    {
        $fanOut = new ContextFanOut(new VariantPriceResolver(21.0));

        $resolved = $fanOut->across($this->variant(), [
            new PriceContext('CZK'),
            new PriceContext('EUR'),
        ]);

        self::assertArrayHasKey(0, $resolved);
        self::assertArrayNotHasKey(1, $resolved, 'The unpriced currency has no answer at all.');
    }

    /**
     * A resolver that *can* transpose is asked once rather than looped, which is the whole
     * reason the interface exists — the surveyed cores all paid for its absence with a
     * fan-out of one call per context.
     */
    #[Test]
    public function a_resolver_with_the_transpose_is_asked_once(): void
    {
        $resolver = new class implements PriceResolver, ResolvesAcrossContexts {
            public int $singleCalls = 0;
            public int $transposeCalls = 0;

            public function resolve(ProductVariant $variant, PriceContext $context): ResolvedPrice
            {
                ++$this->singleCalls;

                throw new PriceNotAvailable($variant->getSku(), $context->currency);
            }

            public function resolveMany(iterable $variants, PriceContext $context): iterable
            {
                return [];
            }

            public function resolveAcross(ProductVariant $variant, array $contexts): iterable
            {
                ++$this->transposeCalls;

                foreach ($contexts as $index => $context) {
                    yield $index => new ResolvedPrice(
                        gross: new Money(1000 * ($index + 1), $context->currency),
                        net: new Money(1000 * ($index + 1), $context->currency),
                        taxRate: 21.0,
                        basis: PriceBasis::Gross,
                    );
                }
            }
        };

        $resolved = new ContextFanOut($resolver)->across($this->variant(), [
            new PriceContext('CZK'),
            new PriceContext('EUR'),
        ]);

        self::assertSame(1, $resolver->transposeCalls);
        self::assertSame(0, $resolver->singleCalls, 'The loop must not run when a transpose exists.');
        self::assertSame(1000, $resolved[0]->gross->amount);
        self::assertSame(2000, $resolved[1]->gross->amount);
    }

    /**
     * A transpose that reports an unpriceable context by *throwing* — the way `resolve()`
     * does — must lose that one context, not every remaining one.
     *
     * `ResolvesAcrossContexts` documents absence as the way to say "no price here", but an
     * implementation whose single-context method throws will naturally spell it the same way
     * in its transpose. Unhandled, one unpriced currency aborts the whole variant's
     * projection. This is the plugin seam the class exists for, so it is the first
     * third-party resolver that meets it.
     */
    #[Test]
    public function a_transpose_that_throws_loses_only_that_context(): void
    {
        $resolver = new class implements PriceResolver, ResolvesAcrossContexts {
            public function resolve(ProductVariant $variant, PriceContext $context): ResolvedPrice
            {
                throw new PriceNotAvailable($variant->getSku(), $context->currency);
            }

            public function resolveMany(iterable $variants, PriceContext $context): iterable
            {
                return [];
            }

            public function resolveAcross(ProductVariant $variant, array $contexts): iterable
            {
                foreach ($contexts as $index => $context) {
                    if ($context->currency === 'EUR') {
                        throw new PriceNotAvailable($variant->getSku(), $context->currency);
                    }

                    yield $index => new ResolvedPrice(
                        gross: new Money(1000, $context->currency),
                        net: new Money(1000, $context->currency),
                        taxRate: 21.0,
                        basis: PriceBasis::Gross,
                    );
                }
            }
        };

        $resolved = new ContextFanOut($resolver)->across($this->variant(), [
            new PriceContext('CZK'),
            new PriceContext('EUR'),
        ]);

        self::assertArrayHasKey(0, $resolved, 'The currency answered before the throw is kept.');
        self::assertArrayNotHasKey(1, $resolved);
    }

    /**
     * Answers are keyed by the context's *position*, not by the context itself. Two contexts
     * can be equal without being identical — two currencies at the same price, say — so
     * pairing answers back to questions by value would mismatch them the first time that
     * happened.
     */
    #[Test]
    public function answers_are_keyed_by_position(): void
    {
        $fanOut = new ContextFanOut(new VariantPriceResolver(21.0));

        $resolved = $fanOut->across($this->variant(), [
            new PriceContext('EUR'),
            new PriceContext('CZK'),
        ]);

        self::assertArrayNotHasKey(0, $resolved);
        self::assertArrayHasKey(1, $resolved, 'The answer belongs to the context that asked it.');
    }
}
