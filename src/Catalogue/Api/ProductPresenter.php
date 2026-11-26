<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api;

use Ajajaj\Catalogue\Entity\Product;

interface ProductPresenter
{
    /**
     * @param list<Product> $products
     *
     * @return list<ProductResource>
     */
    public function presentMany(array $products, string $locale, string $currency): array;

    /**
     * The detail endpoint's shape, so it need not unwrap a one-element list at the call
     * site. An implementation must answer it by the same code path as presentMany(), or the
     * drift this interface exists to prevent comes back through the second method.
     *
     * Mirrors resolve()/resolveMany() on PriceResolver and AvailabilityResolver: the
     * singular form is the convenience, the batched one is the contract.
     */
    public function present(Product $product, string $locale, string $currency): ProductResource;
}
