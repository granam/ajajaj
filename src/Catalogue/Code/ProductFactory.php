<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Code;

use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Psr\Clock\ClockInterface;

/**
 * Creates products, supplying a code and a creation time when the caller has none.
 *
 * This exists because generation needs a sequence and an entity constructor must not
 * reach for a database. Keeping it here leaves Product a plain object that can be built
 * in a test without any infrastructure, while the common case — a small shop that does
 * not care about codes — still never has to invent one.
 *
 * It is also where the clock enters the catalogue: the entity takes an instant it cannot
 * read for itself, and this is the DI-managed collaborator that can.
 */
final readonly class ProductFactory
{
    public function __construct(
        private CodeGenerator $codeGenerator,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param string|null $code an existing identifier from an ERP, a supplier feed or the
     *                          merchant; generated when absent
     * @param string|null $sku  defaults to the product code, which is what a
     *                          single-variant product wants
     */
    public function create(Money $price, ?string $code = null, ?string $sku = null): Product
    {
        return new Product(
            code: $code ?? $this->codeGenerator->generate('product'),
            price: $price,
            createdAt: $this->clock->now(),
            sku: $sku,
        );
    }
}
