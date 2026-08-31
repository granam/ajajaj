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
            $variant = $product->getDefaultVariant();
            $variantId = $variant->getId();

            if ($variantId === null) {
                // Both batch results are keyed by variant id, and identity arrives from
                // PostgreSQL at flush — so casting null yields "" and every unflushed
                // variant keys at the *same* empty string. The lookups below would then
                // find a price, just the wrong one, and each product would be published
                // with whichever answer was written last. Refused for the same reason the
                // projector refuses it: silently wrong data is worse than the failure this
                // guard replaces.
                throw new \LogicException(\sprintf(
                    'A variant must be flushed before it can be presented: its identity comes from the database, and product "%s" has none.',
                    $product->getCode(),
                ));
            }

            $variantId = (string) $variantId;

            // Both resolveMany() contracts are total, so a missing key is a broken resolver
            // rather than a product with nothing to say — there is no coordinate for the
            // answer to be absent at, unlike a price in a currency nobody sells in. Refused
            // here, and named, because indexing straight through would read a property on
            // null: a 500 blaming the request for a plugin's bug, with a stack trace
            // pointing at this class rather than at the resolver that broke the contract.
            //
            // The same guard ResolvingProjector applies, so the two consumers of these
            // resolvers report a breach identically instead of one erroring clearly and the
            // other emitting a warning.
            $price = $prices[$variantId] ?? throw new \LogicException(\sprintf(
                '%s::resolveMany() returned no price for variant "%s"; every variant it is handed must be answered.',
                $this->priceResolver::class,
                $variant->getSku(),
            ));

            $availability = $availabilities[$variantId] ?? throw new \LogicException(\sprintf(
                '%s::resolveMany() returned no availability for variant "%s"; every variant it is handed must be answered.',
                $this->availabilityResolver::class,
                $variant->getSku(),
            ));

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
                availability: $availability->value,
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
