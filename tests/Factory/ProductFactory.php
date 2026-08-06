<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Factory;

use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<Product>
 */
final class ProductFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return Product::class;
    }

    /**
     * Product's constructor takes a code and a price, so the defaults have to supply
     * both — Foundry cannot set a promoted-less constructor argument after the fact.
     *
     * @return array<string, mixed>
     */
    protected function defaults(): array
    {
        return [
            'code' => self::faker()->unique()->numerify('####'),
            'price' => new Money(self::faker()->numberBetween(9900, 299900), 'CZK'),
        ];
    }

    /**
     * Czech is the shop's only live locale today; a product without it is the unusual
     * case, so it belongs in the default rather than in every test.
     */
    protected function initialize(): static
    {
        return $this->afterInstantiate(function (Product $product): void {
            $name = self::faker()->words(3, true);

            $product->translate(
                'cs',
                \ucfirst($name),
                self::faker()->unique()->slug(),
                self::faker()->sentence(),
            );
        });
    }
}
