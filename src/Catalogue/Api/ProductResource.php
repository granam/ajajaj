<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;

/**
 * What a client sees when it asks for a product.
 *
 * A DTO rather than the entity, so the public contract and the storage model can change
 * independently: a variant table, a price list or a translation chain can be reshaped
 * without altering a single published field. API Platform's own guidance points the same
 * way for anything beyond basic CRUD.
 *
 * Note what is *absent*. There is no variant array and no locale list, because today
 * every product has exactly one variant and one requested locale. Adding them later is
 * additive; exposing them now would publish a shape we would have to keep.
 */
#[ApiResource(
    shortName: 'Product',
    operations: [
        new Get(
            uriTemplate: '/products/{code}',
            uriVariables: ['code'],
            // The dotted service id, not the FQCN: API Platform resolves providers from a
            // service locator keyed by the id that carries the api_platform.state_provider
            // tag, and this project tags the dotted id (see CLAUDE.md).
            provider: 'ajajaj.catalogue.api.product_provider',
        ),
    ],
)]
final readonly class ProductResource
{
    public function __construct(
        /** The merchant-facing identifier, not the internal UUID. */
        public string $code,
        public string $name,
        public string $slug,
        public ?string $description,
        /** Minor units — 47000 is 470,00 Kč. Never a float; see Money. */
        public int $price,
        public string $currency,
        /** What a consumer is quoted. B2B net pricing arrives with customer groups. */
        public bool $priceIncludesTax,
        /**
         * Only present when a field fell back to another locale, and then only for the
         * fields that did. Every core surveyed falls back silently, which makes a
         * half-translated catalogue look finished — see docs/product-model.md.
         *
         * @var array<string, string>|null
         */
        public ?array $fallback = null,
    ) {
    }
}
