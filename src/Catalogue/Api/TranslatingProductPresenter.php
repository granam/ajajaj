<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api;

use Ajajaj\Catalogue\Api\Exception\CurrencyNotPriced;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Translation\TranslationResolver;
use Ajajaj\Pricing\Exception\PriceNotAvailable;
use Ajajaj\Pricing\Price\PriceContext;
use Ajajaj\Pricing\Price\PriceResolver;
use Ajajaj\Stock\Availability\AvailabilityResolver;

/**
 * Turns stored products into published representations.
 *
 * Extracted from ProductProvider so a page of products and a single one cannot drift —
 * the detail and list endpoints must describe the same product identically, and the only
 * reliable way to guarantee that is one implementation.
 *
 * Prices are resolved for the whole page in one call. Doing it per product would be N+1
 * against whatever a price list becomes once customer groups and currencies arrive, which
 * is exactly the shape of the Medusa degradation noted in docs/what-people-say.md.
 */
final readonly class TranslatingProductPresenter implements ProductPresenter
{
    public function __construct(
        private TranslationResolver $translationResolver,
        private PriceResolver $priceResolver,
        private AvailabilityResolver $availabilityResolver,
    ) {}

    public function present(array $products, string $locale, string $currency): array
    {
        if ($products === []) {
            return [];
        }

        $priceContext = new PriceContext($currency);

        try {
            // iterator_to_array, because resolveMany is a generator: without draining it
            // here the lookup below would silently see nothing, and a lazy resolver would
            // also throw PriceNotAvailable outside this try — as a 500 rather than a 406.
            $prices = \iterator_to_array($this->priceResolver->resolveMany(
                \array_map(static fn(Product $product): \Ajajaj\Catalogue\Entity\ProductVariant => $product->getDefaultVariant(), $products),
                $priceContext,
            ));
        } catch (PriceNotAvailable $noPrice) {
            // 406, not 500: asking for a currency this shop does not price in is a
            // well-formed request we cannot represent, exactly like an unsupported API
            // version. Letting it surface as a server error would blame us for the
            // client's choice — and hide a real fault behind the same status.
            throw new CurrencyNotPriced($currency, $noPrice->getMessage(), $noPrice);
        }

        // Resolved for the page in one call, for the same reason as prices: per product it
        // is N+1 against whatever the ledger becomes once quantities land.
        $availabilities = \iterator_to_array($this->availabilityResolver->resolveMany(
            \array_map(static fn(Product $product): \Ajajaj\Catalogue\Entity\ProductVariant => $product->getDefaultVariant(), $products),
        ));

        $resources = [];

        foreach ($products as $product) {
            $translation = $this->translationResolver->resolve($product, $locale);
            $variantId = (string) $product->getDefaultVariant()->getId();
            $price = $prices[$variantId];

            // Only fields that actually fell back are reported, and the key is omitted
            // entirely when nothing did — a client should not have to distinguish "no
            // fallback" from "an empty one".
            $fallback = $translation->isFallback()
                ? \array_fill_keys(['name', 'slug', 'description'], $translation->actualLocale)
                : null;

            $resources[] = new ProductResource(
                code: $product->getCode(),
                name: $translation->translation->getName(),
                slug: $translation->translation->getSlug(),
                description: $translation->translation->getDescription(),
                price: $price->gross->amount,
                currency: $price->gross->currency,
                priceIncludesTax: true,
                availability: $availabilities[$variantId]->value,
                fallback: $fallback,
            );
        }

        return $resources;
    }

    public function presentOne(Product $product, string $locale, string $currency): ProductResource
    {
        // Straight through present(), never a second assembly: one product costs a
        // generator drained over one element, and that is the whole price of the detail
        // and list endpoints being unable to describe a product differently.
        return $this->present([$product], $locale, $currency)[0];
    }
}
