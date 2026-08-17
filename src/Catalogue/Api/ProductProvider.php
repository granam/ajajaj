<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api;

use ApiPlatform\Metadata\Operation as OperationMetadata;
use ApiPlatform\State\ProviderInterface;
use Ajajaj\Catalogue\Api\Exception\CurrencyNotPriced;
use Ajajaj\Catalogue\Api\Exception\ProductNotFound;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Translation\TranslationResolver;
use Ajajaj\Pricing\Price\PriceContext;
use Ajajaj\Pricing\Exception\PriceNotAvailable;
use Ajajaj\Pricing\Price\PriceResolver;
use Ajajaj\Stock\Availability\AvailabilityResolver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Turns a stored product into the published representation.
 *
 * The seam where API Platform meets this core's own services: it resolves a translation
 * through the locale chain and a price through the pricing module, then assembles a DTO.
 * Neither resolver knows an HTTP request exists, and the entity never leaves this class.
 *
 * @implements ProviderInterface<ProductResource>
 */
final readonly class ProductProvider implements ProviderInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private TranslationResolver $translationResolver,
        private PriceResolver $priceResolver,
        private AvailabilityResolver $availabilityResolver,
        private RequestStack $requestStack,
        private string $defaultLocale,
        private string $defaultCurrency,
    ) {
    }

    public function provide(OperationMetadata $operation, array $uriVariables = [], array $context = []): ?ProductResource
    {
        $product = $this->entityManager
            ->getRepository(Product::class)
            ->findOneBy(['code' => $uriVariables['code'] ?? null]);

        if ($product === null) {
            throw new ProductNotFound((string) ($uriVariables['code'] ?? ''));
        }

        return $this->present($product);
    }

    private function present(Product $product): ProductResource
    {
        $translation = $this->translationResolver->resolve($product, $this->requestedLocale());

        $currency = $this->requestedCurrency();

        try {
            $price = $this->priceResolver->resolve($product->getDefaultVariant(), new PriceContext($currency));
        } catch (PriceNotAvailable $noPrice) {
            // 406, not 500: asking for a currency this shop does not price in is a
            // well-formed request we cannot represent, exactly like an unsupported API
            // version. Letting it surface as a server error would blame us for the
            // client's choice — and hide a real fault behind the same status.
            throw new CurrencyNotPriced($currency, $noPrice->getMessage(), $noPrice);
        }

        // Only fields that actually fell back are reported, and the key is omitted
        // entirely when nothing did — a client should not have to distinguish "no
        // fallback" from "an empty one".
        $fallback = $translation->isFallback()
            ? \array_fill_keys(['name', 'slug', 'description'], $translation->actualLocale)
            : null;

        return new ProductResource(
            code: $product->getCode(),
            name: $translation->translation->getName(),
            slug: $translation->translation->getSlug(),
            description: $translation->translation->getDescription(),
            price: $price->gross->amount,
            currency: $price->gross->currency,
            priceIncludesTax: true,
            availability: $this->availabilityResolver->resolve($product->getDefaultVariant())->value,
            fallback: $fallback,
        );
    }

    /**
     * Accept-Language, per the README: one product, one URL, the representation
     * negotiated rather than duplicated per language.
     */
    private function requestedLocale(): string
    {
        $request = $this->requestStack->getCurrentRequest();

        if ($request === null) {
            return $this->defaultLocale;
        }

        return $request->getPreferredLanguage() ?? $this->defaultLocale;
    }

    private function requestedCurrency(): string
    {
        return $this->requestStack->getCurrentRequest()?->query->getString('currency')
            ?: $this->defaultCurrency;
    }
}
