<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api;

use Ajajaj\Authorization\RequiresPermission;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation as OperationModel;
use ApiPlatform\OpenApi\Model\Parameter as ParameterModel;
use ApiPlatform\OpenApi\Model\RequestBody as RequestBodyModel;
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
            // No extraProperties, and the absence is the decision rather than an omission:
            // catalogue reads are public. A storefront's listing is anonymous by definition,
            // so requiring a credential would mean shipping one into a browser — and a default
            // that hid rows from whoever did not authenticate is the same trap the availability
            // filter refuses by defaulting to no filter at all.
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
                // Query parameters are declared, not listed here — see
                // CatalogueQueryParameters, which is also what the provider refuses unknown
                // names against, so the two cannot disagree. Only the header remains: it is a
                // different namespace, and one this mechanism deliberately does not cover.
                parameters: [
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
            // API Platform infers the schema from this DTO's constructor but cannot see
            // inside ProductProvider, so what the provider does is documented rather than
            // derived. Its query parameters come from the declarations; the locale
            // negotiation and the 406 are still stated here, having no declaration to
            // carry them.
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
                // Query parameters are declared, not listed here — see
                // CatalogueQueryParameters, which is also what the provider refuses unknown
                // names against, so the two cannot disagree. Only the header remains: it is a
                // different namespace, and one this mechanism deliberately does not cover.
                parameters: [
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
        new Post(
            uriTemplate: '/products',
            status: 201,
            // The permission this operation requires, carried where an operation can carry it:
            // #[ApiResource] takes Post/Patch instances in `operations:`, so there is nowhere
            // to attach another attribute. It names a permission and never a role — which
            // roles hold it is a database row (docs/auth.md).
            extraProperties: [RequiresPermission::KEY => 'catalogue.product:write'],
            // Deserialization and validation are both off, and neither is an optimisation.
            //
            // API Platform would deserialize the body into this DTO, whose properties are
            // typed and non-nullable — so `absent` and `null` become indistinguishable before
            // any code runs, and the three-state contract dies at the framework boundary
            // (docs/write-api.md). The processor reads the raw body instead.
            //
            // Validation is off for a different reason: API Platform's ValidateListener
            // publishes its own ConstraintViolationList body, which is not RFC 9457 and does
            // not match the published Problem schema. The writer validates the *entity* and
            // renders violations as `errors` with `given.pointer`, so there is exactly one
            // error shape in this API.
            deserialize: false,
            validate: false,
            openapi: new OperationModel(
                summary: 'Create a product.',
                description: <<<'MARKDOWN'
                    **`price` is required**, in minor units, and is the only required member:
                    a product cannot exist without one and no default would be right. `code`
                    is generated from the catalogue's sequence when omitted, so a shop that
                    does not care about codes never has to invent one; supply it to keep an
                    identifier a supplier or ERP already uses.

                    `currency` defaults to the shop's own. `translations` is an object keyed
                    by BCP 47 locale, each holding `name`, `slug` and an optional
                    `description`.

                    **Validation failures answer 422** with one problem per failing field in
                    `errors`, each addressing its field by JSON Pointer in `given.pointer`.
                    Every field is reported, so a client corrects a whole body in one round
                    trip rather than one field per attempt.

                    An unknown member is refused rather than ignored: a misspelled field
                    accepted quietly would return 201 having stored nothing under that name.

                    **`Idempotency-Key` is accepted and currently ignored.** It is reserved
                    so that replay protection can be added without a client change; until it
                    is, a retried create makes a second product. Do not rely on it yet.
                    MARKDOWN,
                requestBody: new RequestBodyModel(
                    description: 'The product to create.',
                    content: new \ArrayObject([
                        'application/json' => [
                            'schema' => self::WRITE_SCHEMA,
                            'example' => [
                                'code' => '1560',
                                'price' => 47000,
                                'currency' => 'CZK',
                                'available' => true,
                                'translations' => [
                                    'cs' => [
                                        'name' => 'Kolagen Premium',
                                        'slug' => 'kolagen-premium',
                                        'description' => 'Mořský kolagen s vitamínem C.',
                                    ],
                                ],
                            ],
                        ],
                    ]),
                    required: true,
                ),
                parameters: [
                    new ParameterModel(
                        name: 'Idempotency-Key',
                        in: 'header',
                        description: 'Reserved for replay protection, and ignored today. A client '
                            . 'may send it; it does not yet prevent a retry creating a second product.',
                        required: false,
                        schema: ['type' => 'string'],
                    ),
                ],
                responses: [
                    '201' => new ResponseModel(description: 'The product as a later GET would return it.'),
                    '400' => new ResponseModel(
                        description: 'The body was empty, was not JSON, or was JSON that is not an object.',
                    ),
                    '401' => new ResponseModel(
                        description: 'No usable credential. Send one as `Authorization: Bearer <token>`.',
                    ),
                    '403' => new ResponseModel(
                        description: 'The credential is valid but its holder lacks '
                            . '`catalogue.product:write`. Retrying with the same credential will '
                            . 'not help.',
                    ),
                    '422' => new ResponseModel(
                        description: 'The body parsed but a field broke a rule. One problem per '
                            . 'field in `errors`, each addressed by `given.pointer`.',
                    ),
                ],
            ),
            processor: 'ajajaj.catalogue.api.product_write_processor',
        ),
        new Patch(
            uriTemplate: '/products/{code}',
            uriVariables: ['code'],
            extraProperties: [RequiresPermission::KEY => 'catalogue.product:write'],
            // The media type that carries the semantics. RFC 7386 registers it, and naming it
            // is what tells a client the omission rule without reading prose: a member left
            // out is preserved, not cleared. Accepting plain application/json here would let
            // a client send a merge patch believing PUT semantics applied.
            inputFormats: ['mergepatch' => ['application/merge-patch+json']],
            // API Platform's ReadProvider would otherwise run first and 404 before the
            // processor is reached: it looks for a provider to fetch the product into, and
            // this operation declares none because the processor loads it itself. It has to —
            // applying a patch needs the entity, while a provider yields the read DTO, which
            // has no setters and is not what gets persisted.
            read: false,
            deserialize: false,
            validate: false,
            openapi: new OperationModel(
                summary: 'Change a product, leaving out what should stay as it is.',
                description: <<<'MARKDOWN'
                    **JSON Merge Patch (RFC 7386), sent as
                    `application/merge-patch+json`.** Three states, and the difference between
                    the first two is the whole point:

                    | What you send | What happens |
                    |---|---|
                    | member omitted | left exactly as it was |
                    | `"description": null` | cleared |
                    | `"description": ""` | set to the empty string |

                    This matches the CSV import, where an omitted column preserves and a
                    present-but-empty column clears — so the same product cannot be changed
                    two ways with contradictory results.

                    **There is no PUT.** Full replacement would mean an omitted field unsets
                    the value, the opposite of the rule above, and nothing at the HTTP layer
                    would make a client notice which semantics it was getting. `PUT` answers
                    405.

                    `translations` is patched per locale: naming `cs` leaves `pl` untouched,
                    and `"pl": null` removes that locale's translation entirely. Removing a
                    locale that was never translated succeeds and changes nothing, as
                    merge-patch requires.

                    **`code` cannot be changed** — it is the identifier this product is
                    addressed by, and moving it inside a request that also changes other
                    fields would silently relocate the resource. Sending it answers 422
                    rather than ignoring it.

                    **`currency` may not be sent alone.** It would reinterpret the existing
                    amount in another currency — 47000 CZK becoming 47000 EUR — so send
                    `price` alongside it.
                    MARKDOWN,
                requestBody: new RequestBodyModel(
                    description: 'The members to change. Anything omitted is left alone.',
                    content: new \ArrayObject([
                        'application/merge-patch+json' => [
                            'schema' => self::WRITE_SCHEMA,
                            'example' => [
                                'price' => 52000,
                                'translations' => ['cs' => ['description' => null]],
                            ],
                        ],
                    ]),
                    required: true,
                ),
                responses: [
                    '200' => new ResponseModel(description: 'The product as it now stands.'),
                    '400' => new ResponseModel(
                        description: 'The body was empty, was not JSON, or was JSON that is not an object.',
                    ),
                    '401' => new ResponseModel(
                        description: 'No usable credential. Send one as `Authorization: Bearer <token>`.',
                    ),
                    '403' => new ResponseModel(
                        description: 'The credential is valid but its holder lacks '
                            . '`catalogue.product:write`. Retrying with the same credential will '
                            . 'not help.',
                    ),
                    '404' => new ResponseModel(description: 'No product carries this code.'),
                    '415' => new ResponseModel(
                        description: 'The body was not sent as `application/merge-patch+json`.',
                    ),
                    '422' => new ResponseModel(
                        description: 'A field broke a rule, `code` was sent, or `currency` was sent '
                            . 'without `price`. One problem per failure in `errors`.',
                    ),
                ],
            ),
            processor: 'ajajaj.catalogue.api.product_write_processor',
        ),
    ],
)]
final readonly class ProductResource
{
    /**
     * The shape a write body may take, published for both POST and PATCH.
     *
     * Written out rather than derived from this DTO's constructor, because the two are
     * genuinely different contracts and conflating them would publish a lie in both
     * directions: a write has no `availability` or `fallback` (both are resolved, never
     * stored), and its `translations` are keyed by locale where a read returns one locale
     * already chosen.
     *
     * `additionalProperties: false` is the documented half of a rule the writer enforces —
     * an unknown member is refused, not ignored. A generated client then cannot send a
     * misspelled field and believe it saved.
     *
     * No member is `required` here, because the schema serves PATCH too, where requiring
     * anything would contradict merge-patch. POST's one requirement — `price` — is stated
     * in its description and enforced by the writer, which is the only place that knows
     * which operation it is answering.
     */
    private const array WRITE_SCHEMA = [
        'type' => 'object',
        'additionalProperties' => false,
        'properties' => [
            'code' => [
                'type' => 'string',
                'maxLength' => 64,
                'pattern' => '^[\w-]+$',
                'description' => 'Generated from the catalogue sequence when omitted on create. '
                    . 'Cannot be changed afterwards.',
                'example' => '1560',
            ],
            'price' => [
                'type' => 'integer',
                'minimum' => 0,
                'description' => 'Minor units — 47000 is 470,00 Kč. Required when creating. Zero '
                    . 'is allowed; a negative price is not.',
                'example' => 47000,
            ],
            'currency' => [
                'type' => 'string',
                'pattern' => '^[A-Z]{3}$',
                'description' => 'ISO 4217. Defaults to the shop currency on create; on a patch '
                    . 'it may only be sent together with price.',
                'example' => 'CZK',
            ],
            'available' => [
                'type' => 'boolean',
                'description' => 'Whether the product may be sold. Never a quantity.',
            ],
            'translations' => [
                'type' => 'object',
                'description' => 'Keyed by BCP 47 locale — `cs`, `pl`, `de-AT`. A key that is '
                    . 'not shaped like a language tag is refused. On a patch, each locale is '
                    . 'patched independently and a locale sent as null is removed; on a create '
                    . 'there is nothing to remove, so null is refused there.',
                'additionalProperties' => [
                    'type' => ['object', 'null'],
                    'additionalProperties' => false,
                    'properties' => [
                        'name' => ['type' => 'string', 'maxLength' => 255],
                        'slug' => [
                            'type' => 'string',
                            'maxLength' => 255,
                            'pattern' => '^[a-z0-9]+(?:-[a-z0-9]+)*$',
                        ],
                        'description' => ['type' => ['string', 'null']],
                    ],
                ],
            ],
        ],
    ];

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
