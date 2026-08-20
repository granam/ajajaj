<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Stock\Availability;

use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Entity\ProductVariant;
use Ajajaj\Stock\Availability\Availability;
use Ajajaj\Stock\Availability\FlagAvailabilityResolver;
use Ajajaj\Tests\FixedClock;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * P0 stock, which is a flag and deliberately nothing more.
 *
 * The tests worth having here are the ones that pin the *boundary* rather than the mapping:
 * that this implementation never invents a state it cannot know, and that sellability is
 * asked of the enum rather than re-derived by each caller.
 */
final class FlagAvailabilityResolverTest extends TestCase
{
    private function variant(bool $available): ProductVariant
    {
        $product = new Product('1560', new Money(47000, 'CZK'), FixedClock::instant());

        return new ProductVariant($product, 'SKU-1', new Money(47000, 'CZK'), FixedClock::instant(), $available);
    }

    #[Test]
    public function an_available_variant_is_in_stock(): void
    {
        self::assertSame(
            Availability::InStock,
            (new FlagAvailabilityResolver())->resolve($this->variant(true)),
        );
    }

    #[Test]
    public function an_unavailable_variant_is_out_of_stock(): void
    {
        self::assertSame(
            Availability::OutOfStock,
            (new FlagAvailabilityResolver())->resolve($this->variant(false)),
        );
    }

    /**
     * A flag cannot distinguish "none now, more on Tuesday" from "none, and none promised",
     * so this implementation must never claim either. Asserted so that a later change cannot
     * quietly start guessing a state the data does not support — the states exist for the
     * ledger implementation, not for this one.
     */
    #[Test]
    public function a_flag_never_claims_a_state_it_cannot_know(): void
    {
        $resolver = new FlagAvailabilityResolver();

        foreach ([true, false] as $flag) {
            self::assertNotSame(Availability::OnBackorder, $resolver->resolve($this->variant($flag)));
            self::assertNotSame(Availability::PreOrder, $resolver->resolve($this->variant($flag)));
        }
    }

    /**
     * Sellability is the enum's own answer, so a storefront and a checkout cannot disagree
     * about what "available" means once backorder and pre-order are real.
     */
    #[Test]
    public function only_being_out_of_stock_prevents_a_sale(): void
    {
        self::assertTrue(Availability::InStock->isSellable());
        self::assertTrue(Availability::OnBackorder->isSellable());
        self::assertTrue(Availability::PreOrder->isSellable());
        self::assertFalse(Availability::OutOfStock->isSellable());
    }

    /**
     * Batched resolution is keyed by variant id, because the presenter looks results up by
     * it — a list keyed by position would silently mismatch the moment one variant is
     * skipped.
     */
    #[Test]
    public function many_variants_resolve_keyed_by_variant_id(): void
    {
        $variant = $this->variant(true);

        $resolved = \iterator_to_array((new FlagAvailabilityResolver())->resolveMany([$variant]));

        self::assertSame([(string) $variant->getId() => Availability::InStock], $resolved);
    }
}
