<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api;

use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Translation\TranslationResolver;
use Ajajaj\Pricing\Exception\PriceNotAvailable;
use Ajajaj\Pricing\Price\PriceContext;
use Ajajaj\Pricing\Price\PriceResolver;
use Symfony\Component\HttpKernel\Exception\NotAcceptableHttpException;

interface ProductPresenter
{
    /**
     * @param list<Product> $products
     *
     * @return list<ProductResource>
     */
    public function present(array $products, string $locale, string $currency): array;
}
