<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\QueryParameter;

use Ajajaj\Api\QueryParameter\DeclaresQueryParameters;
use Ajajaj\Api\QueryParameter\OperationName;
use Ajajaj\Api\QueryParameter\QueryParameter;
use Ajajaj\Catalogue\Source\Criteria;
use Ajajaj\Stock\Availability\Availability;

/**
 * What the catalogue's own read endpoints accept.
 *
 * The catalogue declares its parameters through the same interface a plugin would, rather
 * than keeping the constants it used to own and offering declaration only to everyone else.
 * That is deliberate: a mechanism core exempts itself from is one nobody exercises, and the
 * first plugin to declare a parameter would be the first to find out whether it works.
 *
 * Paging, sorting, counting and filtering belong to the collection; `currency` to both,
 * because a price is quoted per currency whether one product is asked for or thirty. Locale
 * is absent from both — it travels in `Accept-Language`, and headers are a different
 * namespace this mechanism deliberately does not cover.
 *
 * `priceMin`/`priceMax` are declared beside `currency` rather than near it in some price
 * module, and that is not an accident of where the code sits: a bound is read in the
 * requested currency, so the two are one question. Splitting them across declarations would
 * let a module remove `currency` while the bounds it gives meaning to stayed accepted.
 *
 * The descriptions and schemas published here are the ones a client reads in `/docs`. They
 * used to live in ProductResource's `#[ApiResource]` attribute, separately from the accepted
 * names, so the documentation and the allow-list could disagree without anything failing.
 */
final readonly class CatalogueQueryParameters implements DeclaresQueryParameters
{
    public function queryParameters(): array
    {
        return [
            new QueryParameter(
                name: 'limit',
                operation: OperationName::ProductCollection,
                description: \sprintf(
                    'Products per page, 1-%d. Defaults to %d, which is also what an empty '
                        . 'value means — a control the client has not set.',
                    Criteria::MAXIMUM_LIMIT,
                    Criteria::DEFAULT_LIMIT,
                ),
                schema: [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => Criteria::MAXIMUM_LIMIT,
                    // Canonical spelling only — `005` is refused, and the price bounds
                    // publish the same pattern for the same reason, because they share the
                    // parser. Documentation rather than enforcement: JSON Schema applies
                    // `pattern` to strings, so a validator will not bind it to an integer.
                    // Stated anyway, so the spelling rule is discoverable in the spec
                    // instead of only at runtime — and stated identically on all three
                    // parameters, so whether to publish these as strings is one question
                    // about the endpoint rather than a divergence between them.
                    'pattern' => '^(0|[1-9][0-9]*)$',
                    'default' => Criteria::DEFAULT_LIMIT,
                ],
            ),
            new QueryParameter(
                name: 'after',
                operation: OperationName::ProductCollection,
                description: 'Opaque cursor from the previous response\'s `next`.',
                schema: ['type' => 'string'],
            ),
            new QueryParameter(
                name: 'sort',
                operation: OperationName::ProductCollection,
                description: 'Field to sort by: code or createdAt. Defaults to createdAt.',
                schema: [
                    'type' => 'string',
                    'enum' => ['code', Criteria::DEFAULT_SORT_FIELD],
                    'default' => Criteria::DEFAULT_SORT_FIELD,
                ],
            ),
            new QueryParameter(
                name: 'direction',
                operation: OperationName::ProductCollection,
                description: 'asc or desc. Defaults to asc.',
                schema: ['type' => 'string', 'enum' => ['asc', 'desc'], 'default' => 'asc'],
            ),
            new QueryParameter(
                name: 'countMode',
                operation: OperationName::ProductCollection,
                description: 'none, estimate or exact. Defaults to none, because counting a '
                    . 'filtered catalogue costs a scan most callers never read. When a total '
                    . 'is returned, read `totalIsExact` rather than assuming: `estimate` may '
                    . 'answer precisely, and a future implementation may cap or approximate.',
                schema: ['type' => 'string', 'enum' => ['none', 'estimate', 'exact'], 'default' => 'none'],
            ),
            new QueryParameter(
                name: 'currency',
                operation: OperationName::ProductCollection,
                description: 'ISO 4217 code, e.g. CZK. Defaults to the shop currency.',
                schema: ['type' => 'string', 'pattern' => '^[A-Z]{3}$', 'example' => 'CZK'],
            ),
            new QueryParameter(
                name: 'currency',
                operation: OperationName::Product,
                description: 'ISO 4217 code, e.g. CZK. Defaults to the shop currency.',
                schema: ['type' => 'string', 'pattern' => '^[A-Z]{3}$', 'example' => 'CZK'],
            ),
            new QueryParameter(
                name: 'availability',
                operation: OperationName::ProductCollection,
                description: 'Keep only products a client can get in one of these states, '
                    . 'repeated per state: `?availability[]=in_stock&availability[]=on_backorder`. '
                    . 'Several states are a union, as ticking two boxes of one facet is. '
                    . 'Omitted, nothing is filtered — the catalogue is not narrowed to '
                    . 'sellable products by default, so an export sees everything and a '
                    . 'storefront asks for what it wants to show. A product matches when '
                    . 'any one of its variants does.',
                // The item schema. QueryParameter::wireSchema() wraps it in the array, so the
                // cases a client reads in /docs are the cases the filter checks against.
                schema: [
                    'type' => 'string',
                    'enum' => \array_column(Availability::cases(), 'value'),
                ],
                multiValue: true,
            ),
            new QueryParameter(
                name: 'priceMin',
                operation: OperationName::ProductCollection,
                description: 'Keep only products with a variant priced at or above this, in '
                    . 'minor units — 50000 is 500,00 Kč. Inclusive, and interpreted in the '
                    . 'requested `currency`. Combine with `priceMax` for a band, or send '
                    . 'either alone for an open-ended one. A product matches when any one of '
                    . 'its variants does.',
                schema: [
                    'type' => 'integer',
                    'minimum' => 0,
                    // No `maximum`. The real ceiling is PHP_INT_MAX, which cannot be
                    // published honestly: JSON numbers are doubles to most clients, so
                    // 9223372036854775807 reads back as 9223372036854776000 — larger than
                    // the bound it claims to state, and refused by the API that published
                    // it. A ceiling no client can round-trip sends one generated from this
                    // spec into the retry loop the value existed to prevent, so the limit
                    // is left to the runtime error, which names it in prose instead.
                    // Canonical spelling only — `0050000` is refused, so the pattern
                    // says so rather than leaving a client to discover it at runtime.
                    'pattern' => '^(0|[1-9][0-9]*)$',
                    'example' => 40000,
                ],
            ),
            new QueryParameter(
                name: 'priceMax',
                operation: OperationName::ProductCollection,
                description: 'Keep only products with a variant priced at or below this, in '
                    . 'minor units — 50000 is 500,00 Kč. Inclusive, and interpreted in the '
                    . 'requested `currency`. Must not be below `priceMin`.',
                schema: [
                    'type' => 'integer',
                    'minimum' => 0,
                    // No `maximum`, for the reason given on `priceMin`.
                    'pattern' => '^(0|[1-9][0-9]*)$',
                    'example' => 60000,
                ],
            ),
        ];
    }
}
