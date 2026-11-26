<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Pricing\Price;

use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Entity\ProductVariant;
use Ajajaj\Pricing\Price\ContextFanOut;
use Ajajaj\Pricing\Price\Exceptions\PriceNotAvailable;
use Ajajaj\Pricing\Price\PriceBasis;
use Ajajaj\Pricing\Price\PriceContext;
use Ajajaj\Pricing\Price\PriceResolver;
use Ajajaj\Pricing\Price\ResolvedPrice;
use Ajajaj\Pricing\Price\ResolvesAcrossContexts;
use Ajajaj\Pricing\Price\VariantPriceResolver;
use Ajajaj\Tests\FixedClock;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ContextFanOutTest extends TestCase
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
     *
     * **The throw is in the middle, and that is what gives the test its teeth.** A generator
     * that throws does not resume, so a catch around the walk cannot skip the offending
     * context — it ends the walk. With the throw last, truncation and per-context omission
     * are indistinguishable and both spellings pass; only a context *after* the throw can
     * tell them apart.
     */
    #[Test]
    public function a_transpose_that_throws_loses_only_that_context(): void
    {
        $resolver = new class implements PriceResolver, ResolvesAcrossContexts {
            public function resolve(ProductVariant $variant, PriceContext $context): ResolvedPrice
            {
                if ($context->currency === 'EUR') {
                    throw new PriceNotAvailable($variant->getSku(), $context->currency);
                }

                return new ResolvedPrice(
                    gross: new Money(1000, $context->currency),
                    net: new Money(1000, $context->currency),
                    taxRate: 21.0,
                    basis: PriceBasis::Gross,
                );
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
            new PriceContext('USD'),
            new PriceContext('GBP'),
        ]);

        self::assertSame(
            [0, 2, 3],
            \array_keys($resolved),
            'Only the context that threw is lost; the ones after it are still priced.',
        );
        self::assertSame('USD', $resolved[2]->gross->currency);
        self::assertSame('GBP', $resolved[3]->gross->currency);
    }

    /**
     * A context the transpose already answered is not asked a second time.
     *
     * The re-drive keeps what the dead generator yielded, so recovery costs one call per
     * *unanswered* context rather than a full second fan-out. Only the throwing context is
     * re-asked, which cannot be avoided: a generator does not report how far it got.
     */
    #[Test]
    public function the_re_drive_asks_only_for_what_the_transpose_did_not_answer(): void
    {
        $resolver = new class implements PriceResolver, ResolvesAcrossContexts {
            /** @var list<string> */
            public array $askedSingly = [];

            public function resolve(ProductVariant $variant, PriceContext $context): ResolvedPrice
            {
                $this->askedSingly[] = $context->currency;

                if ($context->currency === 'EUR') {
                    throw new PriceNotAvailable($variant->getSku(), $context->currency);
                }

                return new ResolvedPrice(
                    gross: new Money(1000, $context->currency),
                    net: new Money(1000, $context->currency),
                    taxRate: 21.0,
                    basis: PriceBasis::Gross,
                );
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

        new ContextFanOut($resolver)->across($this->variant(), [
            new PriceContext('CZK'),
            new PriceContext('EUR'),
            new PriceContext('USD'),
        ]);

        self::assertSame(
            ['EUR', 'USD'],
            $resolver->askedSingly,
            'CZK was answered by the transpose, so only the throw and what followed it are re-asked.',
        );
    }

    /**
     * The re-drive costs nothing when the transpose completes.
     *
     * The fallback loop exists for a transpose that dies mid-walk, and paying for it on
     * every call would undo the reason `ResolvesAcrossContexts` exists — a resolver that can
     * batch is asked once. A transpose that legitimately omits an unpriceable context has
     * not failed, so an omission must not be mistaken for a truncation and re-asked.
     */
    #[Test]
    public function a_transpose_that_omits_a_context_is_not_re_driven(): void
    {
        $resolver = new class implements PriceResolver, ResolvesAcrossContexts {
            public int $singleCalls = 0;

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
                foreach ($contexts as $index => $context) {
                    if ($context->currency === 'EUR') {
                        continue;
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
            new PriceContext('USD'),
        ]);

        self::assertSame([0, 2], \array_keys($resolved), 'The omitted currency stays omitted.');
        self::assertSame(0, $resolver->singleCalls, 'An omission is an answer, so nothing is re-asked.');
    }

    /**
     * A key naming no context is refused by name, not dropped and not carried.
     *
     * Answers are keyed by position, so an index outside `$contexts` cannot be paired back
     * to the question it answers — that is a resolver breaking its contract, not the "no
     * price in this currency" that absence means here. Skipping it would file a plugin's bug
     * under the one spelling this class treats as ordinary; carrying it turns the same bug
     * into an undefined offset inside the projector, far from the resolver that caused it.
     *
     * The same call `ResolvingProjector` makes when `resolveMany()` returns a short result:
     * a batch resolver's broken keying is refused by name.
     */
    #[Test]
    public function a_key_naming_no_context_is_refused(): void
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
                yield 0 => new ResolvedPrice(
                    gross: new Money(1000, 'CZK'),
                    net: new Money(1000, 'CZK'),
                    taxRate: 21.0,
                    basis: PriceBasis::Gross,
                );

                yield 99 => new ResolvedPrice(
                    gross: new Money(1000, 'CZK'),
                    net: new Money(1000, 'CZK'),
                    taxRate: 21.0,
                    basis: PriceBasis::Gross,
                );
            }
        };

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('answered at 99, which names none of the 1 contexts it was handed');

        new ContextFanOut($resolver)->across($this->variant(), [new PriceContext('CZK')]);
    }

    /**
     * A key keyed by currency is reported as the currency, not silently turned into a number.
     *
     * Keying by what the context *is* rather than by where it sat is the likelier way to get
     * this wrong, and PHP will not stop it: the `iterable<int, ResolvedPrice>` type is a
     * docblock, so a string key arrives at runtime and only this guard sees it. Rendering it
     * with `%d` would print "CZK" as position 0 — a position that does exist — and send the
     * author looking at the wrong context.
     */
    #[Test]
    public function a_key_that_is_not_a_position_is_reported_as_it_was_given(): void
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
                // The declared key type is `int`, and breaking it is the whole point: PHP
                // does not enforce a docblock, so this is what a miskeyed transpose actually
                // does at runtime. PHPStan proving it is a violation is the guard's premise,
                // not an objection to the test.
                // @phpstan-ignore generator.keyType
                yield 'CZK' => new ResolvedPrice(
                    gross: new Money(1000, 'CZK'),
                    net: new Money(1000, 'CZK'),
                    taxRate: 21.0,
                    basis: PriceBasis::Gross,
                );
            }
        };

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage("answered at 'CZK', which names none of the 1 contexts");

        new ContextFanOut($resolver)->across($this->variant(), [new PriceContext('CZK')]);
    }

    /**
     * An *eager* transpose that throws has yielded nothing, so the whole fan-out is re-driven.
     *
     * `resolveAcross()` returns `iterable`, not `Generator`, so building the result up front
     * and returning an array is allowed — and then a throw loses the answers it had already
     * computed, because none of them reached the caller. The result is still right; what is
     * lost is the batching, for this variant, which is the cost the catch's comment states
     * and this pins. It is also the concrete reason the interface asks implementations to
     * spell absence by omitting rather than by throwing.
     */
    #[Test]
    public function an_eager_transpose_that_throws_re_drives_every_context(): void
    {
        $resolver = new class implements PriceResolver, ResolvesAcrossContexts {
            /** @var list<string> */
            public array $askedSingly = [];

            public function resolve(ProductVariant $variant, PriceContext $context): ResolvedPrice
            {
                $this->askedSingly[] = $context->currency;

                if ($context->currency === 'EUR') {
                    throw new PriceNotAvailable($variant->getSku(), $context->currency);
                }

                return new ResolvedPrice(
                    gross: new Money(1000, $context->currency),
                    net: new Money(1000, $context->currency),
                    taxRate: 21.0,
                    basis: PriceBasis::Gross,
                );
            }

            public function resolveMany(iterable $variants, PriceContext $context): iterable
            {
                return [];
            }

            public function resolveAcross(ProductVariant $variant, array $contexts): iterable
            {
                $prices = [];

                foreach ($contexts as $index => $context) {
                    if ($context->currency === 'EUR') {
                        throw new PriceNotAvailable($variant->getSku(), $context->currency);
                    }

                    $prices[$index] = new ResolvedPrice(
                        gross: new Money(1000, $context->currency),
                        net: new Money(1000, $context->currency),
                        taxRate: 21.0,
                        basis: PriceBasis::Gross,
                    );
                }

                return $prices;
            }
        };

        $resolved = new ContextFanOut($resolver)->across($this->variant(), [
            new PriceContext('CZK'),
            new PriceContext('EUR'),
            new PriceContext('USD'),
        ]);

        self::assertSame([0, 2], \array_keys($resolved), 'Every priceable context is still answered.');
        self::assertSame(
            ['CZK', 'EUR', 'USD'],
            $resolver->askedSingly,
            'Nothing was yielded before the throw, so the whole fan-out is paid again.',
        );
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
