<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Code;

use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;

/**
 * Creates products, supplying a code when the caller has none.
 *
 * This exists because generation needs a sequence and an entity constructor must not
 * reach for a database. Keeping it here leaves Product a plain object that can be built
 * in a test without any infrastructure, while the common case — a small shop that does
 * not care about codes — still never has to invent one.
 */
final readonly class ProductFactory
{
    public function __construct(
        private CodeGenerator $codeGenerator,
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
            $code ?? $this->codeGenerator->generate('product'),
            $price,
            $sku,
        );
    }
}
