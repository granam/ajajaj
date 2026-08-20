<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api;

use Ajajaj\Catalogue\Api\Exception\CurrencyNotPriced;
use Ajajaj\Catalogue\Api\Exception\ProductNotFound;
use Ajajaj\Catalogue\Api\Exception\UnknownQueryParameter;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Translation\TranslationResolver;
use Ajajaj\Pricing\Exception\PriceNotAvailable;
use Ajajaj\Pricing\Price\PriceContext;
use Ajajaj\Pricing\Price\PriceResolver;
use Ajajaj\Stock\Availability\AvailabilityResolver;
use ApiPlatform\Metadata\Operation as OperationMetadata;
use ApiPlatform\State\ProviderInterface;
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
    /**
     * Every query parameter this endpoint accepts. Locale travels in Accept-Language, which
     * is a header rather than a parameter and so is not listed here.
     */
    private const array ACCEPTED_PARAMETERS = ['currency'];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private TranslationResolver $translationResolver,
        private PriceResolver $priceResolver,
        private AvailabilityResolver $availabilityResolver,
        private RequestStack $requestStack,
        private string $defaultLocale,
        private string $defaultCurrency,
    ) {}

    /**
     * Never null, though the interface permits it: a product that is not found is a
     * problem this endpoint reports, not an empty answer it returns.
     */
    public function provide(OperationMetadata $operation, array $uriVariables = [], array $context = []): ProductResource
    {
        // Before the lookup: a request naming a parameter this endpoint does not accept is
        // malformed whether or not the product exists, and answering 404 first would tell a
        // client its typo was a missing product.
        $this->refuseUnknownParameters();

        $code = $uriVariables['code'] ?? null;
        $code = \is_scalar($code) ? (string) $code : '';

        $product = $this->entityManager
            ->getRepository(Product::class)
            ->findOneBy(['code' => $code]);

        if ($product === null) {
            throw new ProductNotFound($code);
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

    /**
     * Refuses a parameter this endpoint does not accept, rather than ignoring it.
     *
     * The accepted set is complete by construction, not by audit: nothing but this provider
     * reads a query parameter on this route. See ProductCollectionProvider for the same rule
     * and why a plugin will declare its own rather than being exempted from this one.
     *
     * Only the first unknown name is reported — unlike the collection endpoint, which
     * collects, because that one validates values too and a client fixing them one round
     * trip at a time is the cost this avoids. One accepted parameter cannot produce two.
     */
    private function refuseUnknownParameters(): void
    {
        $request = $this->requestStack->getCurrentRequest();

        if ($request === null) {
            return;
        }

        foreach (\array_keys($request->query->all()) as $parameter) {
            if (!\in_array($parameter, self::ACCEPTED_PARAMETERS, true)) {
                throw new UnknownQueryParameter((string) $parameter, self::ACCEPTED_PARAMETERS);
            }
        }
    }
}
