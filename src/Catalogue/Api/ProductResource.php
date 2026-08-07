<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation as OperationModel;
use ApiPlatform\OpenApi\Model\Parameter as ParameterModel;
use ApiPlatform\OpenApi\Model\Response as ResponseModel;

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
            // Everything the *provider* does has to be declared here by hand. API Platform
            // infers the schema from this DTO's constructor, but it cannot see inside
            // ProductProvider — so the currency parameter, the locale negotiation and the
            // 406 would be invisible to a client reading the documentation.
            openapi: new OperationModel(
                summary: 'One product, in the requested locale and currency.',
                description: <<<'MARKDOWN'
                    Looked up by the merchant-facing **code** (`1560`), never by internal id.

                    **Locale** comes from `Accept-Language`. When a field has no translation
                    the locale chain is followed — requested → parent → shop default — and
                    the response carries a `fallback` object naming the locale that actually
                    answered, per field. A fully translated product has no `fallback` key at
                    all.

                    **Currency** defaults to the shop's own. A currency the shop does not
                    price in is refused with `406` rather than converted at a rate, because
                    a converted price is not a price anyone chose to display.
                    MARKDOWN,
                parameters: [
                    new ParameterModel(
                        name: 'currency',
                        in: 'query',
                        description: 'ISO 4217 code, e.g. CZK. Defaults to the shop currency.',
                        required: false,
                        schema: ['type' => 'string', 'pattern' => '^[A-Z]{3}$', 'example' => 'CZK'],
                    ),
                    new ParameterModel(
                        name: 'Accept-Language',
                        in: 'header',
                        description: 'BCP 47 tag, e.g. cs, pl, de-AT. Falls back along the locale chain.',
                        required: false,
                        schema: ['type' => 'string', 'example' => 'cs'],
                    ),
                ],
                responses: [
                    '200' => new ResponseModel(description: 'The product.'),
                    '404' => new ResponseModel(description: 'No product carries this code.'),
                    '406' => new ResponseModel(description: 'The shop does not price in the requested currency.'),
                ],
            ),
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
         * The `@var` above is now genuinely read — phpstan/phpdoc-parser and
         * phpdocumentor/type-resolver are installed, and together they teach Symfony's
         * PropertyInfo that this is a map rather than a list. PHP's own `array` type
         * cannot express the difference, which is why the docblock is load-bearing here.
         *
         * The override remains for a *second*, unrelated reason: from the docblock the
         * generator emits OpenAPI 3.1's `type: ["object","null"]`, and
         * league/openapi-psr7-validator is a JSON Schema draft-4 implementation that
         * cannot read a type array — it reports the nonsense `expected 'array, null',
         * but 'array' given`. Writing 3.0's `nullable` form keeps the contract test able
         * to check this field. Revisit when that validator supports 3.1.
         *
         * @var array<string, string>|null
         */
        #[ApiProperty(
            openapiContext: [
                'type' => 'object',
                'nullable' => true,
                'additionalProperties' => ['type' => 'string'],
                'example' => ['name' => 'cs', 'slug' => 'cs', 'description' => 'cs'],
            ],
        )]
        public ?array $fallback = null,
    ) {
    }
}
