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
    public function present(array $products, string $locale, string $currency): array;
}
