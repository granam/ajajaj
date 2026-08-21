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
            uriTemplate: '/products',
            // No uriVariables: this operation addresses the collection, not one product.
            // `output` is what keeps the envelope intact — without it API Platform
            // normalises against ProductResource and every product collapses to its IRI.
            output: ProductCollectionResource::class,
            read: true,
            openapi: new OperationModel(
                summary: 'A page of products, in the requested locale and currency.',
                description: <<<'MARKDOWN'
                    **Paging is by cursor, not page number.** Follow `next` from the previous
                    response; a request without one starts at the beginning. When `next` is
                    absent, there are no further products. Cursors are opaque — their format
                    is not a contract and will change.

                    Offset paging is deliberately not offered: a product created while a
                    client pages would shift every later page, silently repeating one product
                    and hiding another.

                    **Counting is opt-in** via `count`. The default `none` returns no total,
                    because counting a filtered catalogue costs a scan that most callers
                    never read. `exact` returns `total`.

                    When a total is present so is **`totalIsExact`**, saying whether the
                    number is precise or a lower bound. Branch on that member, never on the
                    mode you requested: `estimate` answers precisely today, and an
                    implementation reading a capped search-engine count would not.

                    **Filtering by `availability`** keeps only products with a variant in one
                    of the named states. It filters the *resolved* availability — the same
                    answer the product itself publishes — so a listing can never disagree with
                    the product page about what is buyable. Nothing is filtered by default.

                    **Filtering by price** takes an arbitrary band through `priceMin` and
                    `priceMax`, in minor units, either one alone giving an open-ended range.
                    Both bounds are inclusive, and both are read in the requested `currency` —
                    so a bound is never compared against another currency's minor units.
                    Fixed bands are deliberately not offered: a shopper types their own
                    numbers, and the band boundaries a storefront renders differ per category.

                    Like `availability`, it filters the *resolved* price rather than a stored
                    column — the same number a price resolver produces for the product page —
                    so the listing and the detail page can never disagree about what a variant
                    costs.

                    **A product matches when any one of its variants does, and `price` is
                    always the default variant's.** So a product with a cheap variant can be
                    kept by a low `priceMax` while publishing a higher `price`: the band was
                    satisfied by a variant this response does not yet describe. Until variants
                    are published, treat `price` as the default variant's price and not as
                    evidence of why the product matched.

                    **Locale and currency** behave exactly as on a single product, including
                    per-field `fallback` disclosure.
                    MARKDOWN,
                parameters: [
                    new ParameterModel(
                        name: 'limit',
                        in: 'query',
                        description: 'Products per page, 1-100. Defaults to 30.',
                        required: false,
                        schema: ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 30],
                    ),
                    new ParameterModel(
                        name: 'after',
                        in: 'query',
                        description: 'Opaque cursor from the previous response\'s `next`.',
                        required: false,
                        schema: ['type' => 'string'],
                    ),
                    new ParameterModel(
                        name: 'sort',
                        in: 'query',
                        description: 'Field to sort by: code or createdAt. Defaults to createdAt.',
                        required: false,
                        schema: ['type' => 'string', 'enum' => ['code', 'createdAt'], 'default' => 'createdAt'],
                    ),
                    new ParameterModel(
                        name: 'direction',
                        in: 'query',
                        description: 'asc or desc. Defaults to asc.',
                        required: false,
                        schema: ['type' => 'string', 'enum' => ['asc', 'desc'], 'default' => 'asc'],
                    ),
                    new ParameterModel(
                        name: 'countMode',
                        in: 'query',
                        description: 'none, estimate or exact. Defaults to none, because counting a '
                            . 'filtered catalogue costs a scan most callers never read. When a total '
                            . 'is returned, read `totalIsExact` rather than assuming: `estimate` may '
                            . 'answer precisely, and a future implementation may cap or approximate.',
                        required: false,
                        schema: ['type' => 'string', 'enum' => ['none', 'estimate', 'exact'], 'default' => 'none'],
                    ),
                    new ParameterModel(
                        name: 'currency',
                        in: 'query',
                        description: 'ISO 4217 code, e.g. CZK. Defaults to the shop currency.',
                        required: false,
                        schema: ['type' => 'string', 'pattern' => '^[A-Z]{3}$', 'example' => 'CZK'],
                    ),
                    new ParameterModel(
                        name: 'availability',
                        in: 'query',
                        description: 'Keep only products a client can get in one of these states, '
                            . 'comma-separated: in_stock, out_of_stock, on_backorder, pre_order. '
                            . 'Several states are a union, as ticking two boxes of one facet is. '
                            . 'Omitted, nothing is filtered — the catalogue is not narrowed to '
                            . 'sellable products by default, so an export sees everything and a '
                            . 'storefront asks for what it wants to show. A product matches when '
                            . 'any one of its variants does.',
                        required: false,
                        schema: [
                            'type' => 'string',
                            'example' => 'in_stock,on_backorder',
                        ],
                    ),
                    new ParameterModel(
                        name: 'priceMin',
                        in: 'query',
                        description: 'Keep only products with a variant priced at or above this, in '
                            . 'minor units — 50000 is 500,00 Kč. Inclusive, and interpreted in the '
                            . 'requested `currency`. Combine with `priceMax` for a band, or send '
                            . 'either alone for an open-ended one. A product matches when any one of '
                            . 'its variants does.',
                        required: false,
                        schema: [
                            'type' => 'integer',
                            'minimum' => 0,
                            // Published so the spec refuses what the API refuses: a bound is
                            // rejected above this, and a client generated from a schema without
                            // it would emit a value its own contract called valid.
                            'maximum' => \PHP_INT_MAX,
                            // Canonical spelling only — `0050000` is refused, so the pattern
                            // says so rather than leaving a client to discover it at runtime.
                            'pattern' => '^(0|[1-9][0-9]*)$',
                            'example' => 40000,
                        ],
                    ),
                    new ParameterModel(
                        name: 'priceMax',
                        in: 'query',
                        description: 'Keep only products with a variant priced at or below this, in '
                            . 'minor units — 50000 is 500,00 Kč. Inclusive, and interpreted in the '
                            . 'requested `currency`. Must not be below `priceMin`.',
                        required: false,
                        schema: [
                            'type' => 'integer',
                            'minimum' => 0,
                            // Published so the spec refuses what the API refuses: a bound is
                            // rejected above this, and a client generated from a schema without
                            // it would emit a value its own contract called valid.
                            'maximum' => \PHP_INT_MAX,
                            // Canonical spelling only — `0050000` is refused, so the pattern
                            // says so rather than leaving a client to discover it at runtime.
                            'pattern' => '^(0|[1-9][0-9]*)$',
                            'example' => 60000,
                        ],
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
                    '200' => new ResponseModel(description: 'A page of products.'),
                    '400' => new ResponseModel(
                        description: 'An unknown sort field, an out-of-range or unrecognised parameter '
                            . 'value, or an unreadable cursor. Distinguish by `type`.',
                    ),
                    '406' => new ResponseModel(description: 'The shop does not price in the requested currency.'),
                ],
            ),
            provider: 'ajajaj.catalogue.api.product_collection_provider',
        ),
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
         * Whether this can be bought.
         *
         * A string enum value, never a quantity and never a boolean. A number would be a
         * promise this shop cannot keep — nothing counts anything yet — and a boolean could
         * not grow the cases without breaking every client that stored it.
         *
         * The enum is listed in the schema explicitly. Reflection sees only `string`, so
         * without this a client would be told to expect any string and could not branch
         * safely; `on_backorder` and `pre_order` are published now precisely so a client
         * written today already handles them when the stock ledger starts returning them.
         */
        #[ApiProperty(openapiContext: [
            'enum' => ['in_stock', 'out_of_stock', 'on_backorder', 'pre_order'],
            'example' => 'in_stock',
            'description' => 'Whether the product can be bought. Only in_stock and out_of_stock '
                . 'occur today; on_backorder and pre_order are part of the contract and will '
                . 'occur once stock is tracked as quantities. Branch on all four.',
        ])]
        public string $availability,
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
         * No openapiContext override is needed: the published schema is correct 3.1, and
         * the contract test down-converts its own copy for a validator that only reads
         * draft-4 (tests/Api/OpenApi31ToDraft4.php).
         *
         * @var array<string, string>|null
         */
        public ?array $fallback = null,
    ) {}
}
