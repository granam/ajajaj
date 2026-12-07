<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api;

use Ajajaj\Api\Idempotency\AcceptsIdempotencyKey;
use Ajajaj\Api\RateLimit\RateLimited;
use Ajajaj\Authorization\RequiresPermission;
use Ajajaj\Identity\Api\AccessTokenSecuritySchemeOpenApiFactory;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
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
            name: self::COLLECTION_OPERATION,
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

                    **Counting is opt-in** via `countMode`. The default `none` returns no total,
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
            provider: 'ajajaj.catalogue.product_collection_provider',
        ),
        new Get(
            uriTemplate: '/products/{code}',
            name: self::ITEM_OPERATION,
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
            provider: 'ajajaj.catalogue.product_provider',
        ),
        new Post(
            uriTemplate: '/products',
            name: self::CREATE_OPERATION,
            status: 201,
            // The permission this operation requires, carried where an operation can carry it:
            // #[ApiResource] takes Post/Patch instances in `operations:`, so there is nowhere
            // to attach another attribute. It names a permission and never a role — which
            // roles hold it is a database row (docs/auth.md).
            extraProperties: [
                RequiresPermission::KEY => 'catalogue.product:write',
                // Says this operation takes an Idempotency-Key, which the listener enforces.
                // Declared rather than inferred from the method: PATCH is idempotent under
                // merge-patch and needs no key today, but one computing a value from the
                // current one — a `+10%` over a price list — would, and it should say so
                // itself rather than make the mechanism grow an opinion about which patches
                // are safe.
                AcceptsIdempotencyKey::KEY => true,
                RateLimited::KEY => true,
            ],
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
                security: [[AccessTokenSecuritySchemeOpenApiFactory::NAME => []]],
                description: <<<'MARKDOWN'
                    **`price` is required**, in minor units, and is the only required member:
                    a product cannot exist without one and no default would be right. `code`
                    is generated from the catalogue's sequence when omitted, so a shop that
                    does not care about codes never has to invent one; supply it to keep an
                    identifier a supplier or ERP already uses.

                    `currency` defaults to the shop's own. `translations` is an object keyed
                    by BCP 47 locale, each holding `name`, `slug` and an optional
                    `description`.

                    **Validation failures answer 422** with one problem per failing field,
                    each addressing its field by JSON Pointer in `metadata.given.pointer`;
                    several arrive together in `errors`, a single one is the problem itself.
                    Every field is reported, so a client corrects a whole body in one round
                    trip rather than one field per attempt.

                    An unknown member is refused rather than ignored: a misspelled field
                    accepted quietly would return 201 having stored nothing under that name.

                    **`Idempotency-Key` prevents a retry creating a second product.** Send a
                    value unique to the request — a UUID per create — and a repeat carrying
                    the same key is answered with the first attempt's stored response, status
                    and body alike, rather than creating again. A replay is marked
                    `Idempotent-Replay: true`, which is for reading logs by: a client needs
                    no branch on it, since a replay is deliberately indistinguishable from
                    the answer it repeats.

                    Two repeats are not replays. A key whose first request is **still
                    running** answers `423`, because nothing is stored yet and the race is
                    the case deduplication exists for — retry shortly and the replay follows.
                    A key that already answered a **different** request answers `409`: that
                    is a client bug, and replaying somebody else's response would look like
                    success while ignoring what was asked.

                    Keys are remembered for **24 hours**. After that the same key is a fresh
                    one, so a retry beyond the window creates a second product — which is why
                    a retry policy has to be shorter than it.

                    A key is only claimed once the request is authenticated and authorized, so
                    a `401`, `403` or `406` leaves it unused and the corrected request is a
                    first attempt rather than a replay of its own refusal.

                    **Writes are rate limited per account**, and a replay or a `423` counts
                    too. A `429` claims no key, so retrying after `Retry-After` with the same
                    key is a first attempt.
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
                        // No `example:`: Swagger UI pre-fills it, and a key must be unique per request.
                        description: 'Unique per request — a UUID such as '
                            . '`3f1a9c2e-7b4d-4e51-9a2f-8c6d0e1b5a37` is the usual choice. A repeat '
                            . 'carrying the same key replays the first response instead of creating '
                            . 'again. Remembered for 24 hours.',
                        required: false,
                        schema: ['type' => 'string'],
                    ),
                ],
                responses: [
                    '201' => new ResponseModel(description: 'The product as a later GET would return it.'),
                    '400' => new ResponseModel(
                        description: 'The body was empty, was not JSON, was JSON that is not an '
                            . 'object, or the `Idempotency-Key` was over-long or not printable '
                            . 'ASCII. Distinguish by `type`.',
                    ),
                    '401' => new ResponseModel(
                        description: 'No usable credential. Send an access token from `POST /auth/token` as '
                            . '`Authorization: Bearer <accessToken>`.',
                    ),
                    '403' => new ResponseModel(
                        description: 'The credential is valid but its holder lacks '
                            . '`catalogue.product:write`. Retrying with the same credential will '
                            . 'not help.',
                    ),
                    '409' => new ResponseModel(
                        description: 'The `Idempotency-Key` already answered a different request. '
                            . 'Retrying unchanged will not help; send a key not used before.',
                    ),
                    '422' => new ResponseModel(
                        description: 'The body parsed but a field broke a rule or is unknown, '
                            . 'addressed by `metadata.given.pointer`. Several failures arrive '
                            . 'together in `errors`; a single one is the problem itself.',
                    ),
                    '423' => new ResponseModel(
                        description: 'A request carrying the same `Idempotency-Key` is still being '
                            . 'processed. Retry shortly: the answer will then be replayed.',
                    ),
                    '429' => new ResponseModel(
                        description: self::RATE_LIMIT_EXCEEDED,
                        headers: new \ArrayObject(self::RETRY_AFTER_HEADER),
                    ),
                    '503' => new ResponseModel(
                        description: 'The idempotency store could not be reached, so this request '
                            . 'could not be told apart from a retry of itself. Nothing was created; '
                            . 'retry after `Retry-After`.',
                    ),
                ],
            ),
            processor: 'ajajaj.catalogue.product_write_processor',
        ),
        new Patch(
            uriTemplate: '/products/{code}',
            name: self::PATCH_OPERATION,
            uriVariables: ['code'],
            extraProperties: [
                RequiresPermission::KEY => 'catalogue.product:write',
                RateLimited::KEY => true,
            ],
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
                security: [[AccessTokenSecuritySchemeOpenApiFactory::NAME => []]],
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

                    **The media type is the contract.** A body sent as plain JSON is refused
                    with `415`, so a client cannot have its omissions read any other way than
                    as "leave this alone".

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
                        description: 'No usable credential. Send an access token from `POST /auth/token` as '
                            . '`Authorization: Bearer <accessToken>`.',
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
                            . 'without `price`. Several failures arrive together in `errors`; a '
                            . 'single one is the problem itself.',
                    ),
                    '429' => new ResponseModel(
                        description: self::RATE_LIMIT_EXCEEDED,
                        headers: new \ArrayObject(self::RETRY_AFTER_HEADER),
                    ),
                ],
            ),
            processor: 'ajajaj.catalogue.product_write_processor',
        ),
        // Present only where the deployment offers PUT (config/packages/put.yaml); elsewhere
        // OptInPutResourceMetadataCollectionFactory removes it, route and documentation alike.
        new Put(
            uriTemplate: '/products/{code}',
            name: self::REPLACE_OPERATION,
            uriVariables: ['code'],
            extraProperties: [
                RequiresPermission::KEY => 'catalogue.product:write',
                RateLimited::KEY => true,
            ],
            // The same three switches as PATCH, for the same reasons: the processor loads the
            // entity itself, must see which members were sent, and renders its own 422s.
            read: false,
            deserialize: false,
            validate: false,
            openapi: new OperationModel(
                summary: 'Replace a product: what the body leaves out is gone afterwards.',
                security: [[AccessTokenSecuritySchemeOpenApiFactory::NAME => []]],
                description: <<<'MARKDOWN'
                    **Full replacement (RFC 9110).** The body is the whole product, and the
                    product afterwards is what `POST` would have created from the same body, at
                    this code:

                    | Left out of the body | Afterwards |
                    |---|---|
                    | `description` of a locale | cleared |
                    | a whole locale | that translation removed |
                    | `currency` | the shop currency |
                    | `available` | `true` |
                    | `price`, or the shop locale's translation | refused with `422`; nothing is stored |

                    To change some members and keep the rest, send `PATCH` as
                    `application/merge-patch+json`. That media type is refused here with
                    `415`, so a patch cannot reach this operation and clear what it left out.

                    **`code` may be sent only unchanged.** It is the address this product
                    answers at; a different one is refused with `422` rather than moving it.
                    A code no product carries is `404`: PUT does not create.

                    A locale sent as `null` is refused: in a whole product a locale is listed
                    or left out, and `null` is merge-patch's way of removing one.

                    Variants are not part of the write shape yet: like `PATCH`, this writes the
                    product's default variant only, and any other variant is left as it is.
                    MARKDOWN,
                requestBody: new RequestBodyModel(
                    description: 'The whole product.',
                    content: new \ArrayObject([
                        'application/json' => [
                            'schema' => self::REPLACE_SCHEMA,
                            'example' => [
                                'price' => 52000,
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
                responses: [
                    '200' => new ResponseModel(description: 'The product as it now stands.'),
                    '400' => new ResponseModel(
                        description: 'The body was empty, was not JSON, or was JSON that is not an object.',
                    ),
                    '401' => new ResponseModel(
                        description: 'No usable credential. Send an access token from `POST /auth/token` as '
                            . '`Authorization: Bearer <accessToken>`.',
                    ),
                    '403' => new ResponseModel(
                        description: 'The credential is valid but its holder lacks '
                            . '`catalogue.product:write`. Retrying with the same credential will '
                            . 'not help.',
                    ),
                    '404' => new ResponseModel(description: 'No product carries this code.'),
                    '415' => new ResponseModel(
                        description: 'The body was not sent as JSON; a merge patch belongs to `PATCH`.',
                    ),
                    '422' => new ResponseModel(
                        description: 'A field broke a rule, a required member was left out, or `code` '
                            . 'differs from the one in the path. Several failures arrive together '
                            . 'in `errors`; a single one is the problem itself.',
                    ),
                    '429' => new ResponseModel(
                        description: self::RATE_LIMIT_EXCEEDED,
                        headers: new \ArrayObject(self::RETRY_AFTER_HEADER),
                    ),
                ],
            ),
            processor: 'ajajaj.catalogue.product_write_processor',
        ),
    ],
)]
readonly class ProductResource
{
    /*
     * Each is also the route name, and the published operationId is derived from it, so the values
     * are the ones API Platform used to derive from template and method; changing one changes
     * `/openapi`.
     */
    public const string COLLECTION_OPERATION = '_api_/products_get';
    public const string ITEM_OPERATION = '_api_/products/{code}_get';
    public const string CREATE_OPERATION = '_api_/products_post';
    public const string PATCH_OPERATION = '_api_/products/{code}_patch';
    public const string REPLACE_OPERATION = '_api_/products/{code}_put';

    private const string RATE_LIMIT_EXCEEDED = 'This account made more writes than its budget allows. Nothing '
        . 'was carried out; retry after `Retry-After`.';

    private const array RETRY_AFTER_HEADER = [
        'Retry-After' => [
            'description' => 'Seconds to wait before the next write can succeed.',
            'schema' => ['type' => 'integer', 'minimum' => 1],
        ],
    ];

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

    /**
     * The write shape with what replacement cannot do without marked `required` and a locale
     * that may not be null, neither of which the schema shared by POST and PATCH may say.
     */
    private const array REPLACE_SCHEMA = [
        'required' => ['price', 'translations'],
        'properties' => [
            'code' => [
                'description' => 'May be left out; when sent, it must be the code in the path.',
            ] + self::WRITE_SCHEMA['properties']['code'],
            'translations' => [
                'description' => 'Keyed by BCP 47 locale, and must include the shop locale. A locale '
                    . 'left out is removed; null is refused, as merge-patch spells a removal that way.',
                'additionalProperties' => [
                    'type' => 'object',
                    'required' => ['name', 'slug'],
                ] + self::WRITE_SCHEMA['properties']['translations']['additionalProperties'],
            ] + self::WRITE_SCHEMA['properties']['translations'],
        ] + self::WRITE_SCHEMA['properties'],
    ] + self::WRITE_SCHEMA;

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
