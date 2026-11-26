<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Factory;

use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Tests\FixedClock;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<Product>
 */
class ProductFoundryFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return Product::class;
    }

    /**
     * Product's constructor takes a code, a price and a creation time, so the defaults have
     * to supply all three — Foundry cannot set a promoted-less constructor argument after
     * the fact.
     *
     * `createdAt` is a fixed instant rather than "now" so a test that cares about ordering
     * can override it with a meaningful value and one that does not gets a stable, readable
     * timestamp instead of the moment the suite ran.
     *
     * @return array<string, mixed>
     */
    protected function defaults(): array
    {
        return [
            'code' => self::faker()->unique()->numerify('####'),
            'price' => new Money(self::faker()->numberBetween(9900, 299900), 'CZK'),
            'createdAt' => FixedClock::instant(),
        ];
    }

    /**
     * Czech is the shop's only live locale today; a product without it is the unusual
     * case, so it belongs in the default rather than in every test.
     */
    protected function initialize(): static
    {
        return $this->afterInstantiate(function (Product $product): void {
            $words = self::faker()->words(3);
            \assert(\is_array($words));

            $name = \implode(' ', $words);

            $product->translate(
                'cs',
                \ucfirst($name),
                self::faker()->unique()->slug(),
                self::faker()->sentence(),
            );
        });
    }
}
