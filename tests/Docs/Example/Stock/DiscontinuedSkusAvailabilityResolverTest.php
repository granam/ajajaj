<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Docs\Example\Stock;

use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Entity\ProductVariant;
use Ajajaj\Stock\Availability\Availability;
use Ajajaj\Stock\Availability\AvailabilityResolver;
use Ajajaj\Stock\Availability\FlagAvailabilityResolver;
use Ajajaj\Tests\Docs\Example\ExampleServices;
use Ajajaj\Tests\FixedClock;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\Uid\Uuid;

class DiscontinuedSkusAvailabilityResolverTest extends TestCase
{
    /**
     * With an id, as persisting would give it: a batch is keyed by variant id.
     */
    private function variant(string $sku, bool $available = true): ProductVariant
    {
        $product = new Product('1560', new Money(47000, 'CZK'), FixedClock::instant());
        $variant = new ProductVariant($product, $sku, new Money(47000, 'CZK'), FixedClock::instant(), $available);
        new \ReflectionProperty(ProductVariant::class, 'id')->setValue($variant, Uuid::v7());

        return $variant;
    }

    private function configuredResolver(): AvailabilityResolver
    {
        $container = ExampleServices::load(__DIR__ . '/services.yaml', [
            'ajajaj.stock.availability_resolver' => new Definition(FlagAvailabilityResolver::class),
        ]);
        $container->compile();

        $resolver = ExampleServices::service($container, 'ajajaj.stock.availability_resolver');
        self::assertInstanceOf(DiscontinuedSkusAvailabilityResolver::class, $resolver);

        return $resolver;
    }

    #[Test]
    public function a_discontinued_sku_is_out_of_stock_whatever_its_flag_says(): void
    {
        self::assertSame(
            Availability::OutOfStock,
            $this->configuredResolver()->resolve($this->variant('TEA-OOLONG-50')),
        );
    }

    #[Test]
    public function any_other_sku_is_answered_by_the_resolver_it_decorates(): void
    {
        $resolver = $this->configuredResolver();

        self::assertSame(Availability::InStock, $resolver->resolve($this->variant('TEA-SENCHA-50')));
        self::assertSame(Availability::OutOfStock, $resolver->resolve($this->variant('TEA-SENCHA-100', false)));
    }

    #[Test]
    public function a_page_of_variants_gets_one_answer_each(): void
    {
        $discontinued = $this->variant('TEA-OOLONG-100');
        $current = $this->variant('TEA-SENCHA-50');

        $resolved = \iterator_to_array($this->configuredResolver()->resolveMany([$discontinued, $current]));

        $expected = [
            (string) $discontinued->getId() => Availability::OutOfStock,
            (string) $current->getId() => Availability::InStock,
        ];
        \ksort($expected);
        \ksort($resolved);
        self::assertSame($expected, $resolved);
    }
}
