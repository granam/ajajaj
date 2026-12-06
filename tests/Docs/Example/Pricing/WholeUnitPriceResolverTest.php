<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Docs\Example\Pricing;

use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Entity\ProductVariant;
use Ajajaj\Pricing\Price\PriceContext;
use Ajajaj\Pricing\Price\PriceResolver;
use Ajajaj\Pricing\Price\VariantPriceResolver;
use Ajajaj\Tests\Docs\Example\ExampleServices;
use Ajajaj\Tests\FixedClock;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Definition;

class WholeUnitPriceResolverTest extends TestCase
{
    private function variantPriced(int $amount): ProductVariant
    {
        return new Product('1560', new Money($amount, 'CZK'), FixedClock::instant())->getDefaultVariant();
    }

    private function configuredResolver(): PriceResolver
    {
        $container = ExampleServices::load(__DIR__ . '/services.yaml', [
            'ajajaj.pricing.price_resolver' => new Definition(VariantPriceResolver::class, [21.0]),
        ]);
        $container->compile();

        $resolver = ExampleServices::service($container, 'ajajaj.pricing.price_resolver');
        self::assertInstanceOf(WholeUnitPriceResolver::class, $resolver);

        return $resolver;
    }

    #[Test]
    public function its_configuration_puts_it_in_front_of_the_core_resolver(): void
    {
        $price = $this->configuredResolver()->resolve($this->variantPriced(47049), new PriceContext('CZK'));

        self::assertSame(47000, $price->gross->amount);
    }

    #[Test]
    public function a_half_rounds_up_and_the_net_follows_the_rounded_gross(): void
    {
        $price = $this->configuredResolver()->resolve($this->variantPriced(47050), new PriceContext('CZK'));

        self::assertSame(47100, $price->gross->amount);
        self::assertSame(38926, $price->net->amount);
    }

    #[Test]
    public function a_page_of_variants_is_rounded_one_answer_each(): void
    {
        $variants = [$this->variantPriced(39949)];

        $prices = \iterator_to_array($this->configuredResolver()->resolveMany($variants, new PriceContext('CZK')));

        self::assertCount(1, $prices);
        self::assertSame(39900, \array_first($prices)->gross->amount);
    }
}
