<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Api;

use Ajajaj\Catalogue\Api\ProductPresenter;
use Ajajaj\Catalogue\Api\TranslatingProductPresenter;
use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Entity\ProductVariant;
use Ajajaj\Catalogue\Translation\TranslationResolver;
use Ajajaj\Pricing\Price\PriceBasis;
use Ajajaj\Pricing\Price\PriceContext;
use Ajajaj\Pricing\Price\PriceResolver;
use Ajajaj\Pricing\Price\ResolvedPrice;
use Ajajaj\Stock\Availability\Availability;
use Ajajaj\Stock\Availability\AvailabilityResolver;
use Ajajaj\Tests\FixedClock;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What the presenter does with a resolver that answers for fewer variants than it was handed.
 *
 * Both `resolveMany()` contracts are total, so a short result is a broken resolver rather
 * than a product with nothing to say. These pin that the presenter says so — naming the
 * resolver and the variant — instead of emitting an `Undefined array key` warning and then
 * failing on `->gross` or `->value`, which is a 500 that blames the request.
 *
 * The seam is the point: both P0 implementations answer for every variant, so this can only
 * be reached by a plugin — a ledger-backed availability resolver, or pricing from a
 * supplier's API. It is the same guard `ResolvingProjector` already applies, so the two
 * consumers of these resolvers report a contract breach identically.
 */
class ProductPresenterTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager->persist(new Locale('cs', default: true));
        $this->entityManager->flush();
    }

    /**
     * Flushed rather than constructed: a variant's id arrives from PostgreSQL, and the id is
     * what both resolvers key their answers by.
     */
    private function persistProduct(string $code): Product
    {
        $product = new Product($code, new Money(47000, 'CZK'), FixedClock::instant());
        $product->translate('cs', 'Kolagenový krém', 'kolagenovy-krem', 'Popis.');

        $this->entityManager->persist($product);
        $this->entityManager->flush();

        return $product;
    }

    private function presenterWith(PriceResolver $prices, AvailabilityResolver $availabilities): ProductPresenter
    {
        return new TranslatingProductPresenter(
            self::getContainer()->get(TranslationResolver::class),
            $prices,
            $availabilities,
        );
    }

    private function answeringPrices(): PriceResolver
    {
        return new class implements PriceResolver {
            public function resolve(ProductVariant $variant, PriceContext $context): ResolvedPrice
            {
                return new ResolvedPrice(
                    gross: $variant->getPrice(),
                    net: $variant->getPrice(),
                    taxRate: 21.0,
                    basis: PriceBasis::Gross,
                );
            }

            public function resolveMany(iterable $variants, PriceContext $context): iterable
            {
                foreach ($variants as $variant) {
                    yield (string) $variant->getId() => $this->resolve($variant, $context);
                }
            }
        };
    }

    private function answeringAvailability(): AvailabilityResolver
    {
        return new class implements AvailabilityResolver {
            public function resolve(ProductVariant $variant): Availability
            {
                return Availability::InStock;
            }

            public function resolveMany(iterable $variants): iterable
            {
                foreach ($variants as $variant) {
                    yield (string) $variant->getId() => $this->resolve($variant);
                }
            }
        };
    }

    #[Test]
    public function a_price_resolver_that_skips_a_variant_is_refused(): void
    {
        $product = $this->persistProduct('2101');

        $silentlyIncomplete = new class implements PriceResolver {
            public function resolve(ProductVariant $variant, PriceContext $context): ResolvedPrice
            {
                throw new \LogicException('Not reached: the presenter batches.');
            }

            public function resolveMany(iterable $variants, PriceContext $context): iterable
            {
                return [];
            }
        };

        $presenter = $this->presenterWith($silentlyIncomplete, $this->answeringAvailability());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/returned no price for variant/');

        $presenter->presentMany([$product], 'cs', 'CZK');
    }

    #[Test]
    public function an_availability_resolver_that_skips_a_variant_is_refused(): void
    {
        $product = $this->persistProduct('2102');

        $silentlyIncomplete = new class implements AvailabilityResolver {
            public function resolve(ProductVariant $variant): Availability
            {
                return Availability::InStock;
            }

            public function resolveMany(iterable $variants): iterable
            {
                return [];
            }
        };

        $presenter = $this->presenterWith($this->answeringPrices(), $silentlyIncomplete);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/returned no availability for variant/');

        $presenter->presentMany([$product], 'cs', 'CZK');
    }

    /**
     * The failure names the resolver's class, not just the variant.
     *
     * A short result is a plugin's bug, and the shop owner reading the log holds a stack
     * trace pointing at the presenter — which is the one class that is definitely not at
     * fault. Naming the implementation is what turns the report into an address.
     */
    #[Test]
    public function the_refusal_names_the_resolver_that_broke_the_contract(): void
    {
        $product = $this->persistProduct('2103');

        $silentlyIncomplete = new class implements AvailabilityResolver {
            public function resolve(ProductVariant $variant): Availability
            {
                return Availability::InStock;
            }

            public function resolveMany(iterable $variants): iterable
            {
                return [];
            }
        };

        $presenter = $this->presenterWith($this->answeringPrices(), $silentlyIncomplete);

        $this->expectExceptionMessageMatches('/' . \preg_quote($silentlyIncomplete::class, '/') . '/');

        $presenter->presentMany([$product], 'cs', 'CZK');
    }

    /**
     * An unflushed variant is refused, rather than colliding with every other unflushed one.
     *
     * Identity arrives from PostgreSQL at flush, so `getId()` is null before it and casting
     * that to a string yields `""`. Every unflushed variant therefore keys the batch results
     * at the *same* empty string — the guard above is satisfied, and each product is
     * published with whichever price happened to be written last. Silent wrong data, which
     * is worse than the 500 this change exists to prevent.
     *
     * `ResolvingProjector` already refuses an unflushed variant for the same reason. This is
     * the one place the two consumers still diverged.
     */
    #[Test]
    public function an_unflushed_variant_is_refused_rather_than_keyed_at_the_empty_string(): void
    {
        // Deliberately not persisted: this is the state the guard is about.
        $product = new Product('2106', new Money(47000, 'CZK'), FixedClock::instant());
        $product->translate('cs', 'Kolagenový krém', 'kolagenovy-krem', 'Popis.');

        $presenter = $this->presenterWith($this->answeringPrices(), $this->answeringAvailability());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/must be flushed/');

        $presenter->presentMany([$product], 'cs', 'CZK');
    }

    /**
     * The detail endpoint is guarded too, and by the same code rather than a second copy.
     *
     * `present()` delegates to `presentMany()`, so this passes for free today — which is
     * exactly why it is pinned: an implementation that stopped delegating would satisfy the
     * interface, keep every other test green, and quietly leave one endpoint reading a
     * property on null.
     */
    #[Test]
    public function the_single_product_path_is_guarded_by_the_same_check(): void
    {
        $product = $this->persistProduct('2105');

        $silentlyIncomplete = new class implements AvailabilityResolver {
            public function resolve(ProductVariant $variant): Availability
            {
                return Availability::InStock;
            }

            public function resolveMany(iterable $variants): iterable
            {
                return [];
            }
        };

        $presenter = $this->presenterWith($this->answeringPrices(), $silentlyIncomplete);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/returned no availability for variant/');

        $presenter->present($product, 'cs', 'CZK');
    }

    /**
     * A resolver answering for every variant is untouched by the guard — the ordinary path
     * still presents, so the check cannot be passing by refusing everything.
     */
    #[Test]
    public function a_resolver_that_answers_every_variant_presents_normally(): void
    {
        $product = $this->persistProduct('2104');

        $presented = $this->presenterWith($this->answeringPrices(), $this->answeringAvailability())
            ->presentMany([$product], 'cs', 'CZK');

        self::assertCount(1, $presented);
        self::assertSame('2104', $presented[0]->code);
        self::assertSame(47000, $presented[0]->price);
        self::assertSame('in_stock', $presented[0]->availability);
    }
}
