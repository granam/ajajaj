<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api;

/**
 * A page of products, plus how to ask for the next one.
 *
 * Deliberately *not* an #[ApiResource]. API Platform replaces any nested resource with its
 * IRI, so declaring this one turned every product in the page into the string
 * "/products/1001" and dropped `next` and `total` entirely. It is the shape one operation
 * returns, not an addressable thing of its own — the operation itself is declared on
 * ProductResource.
 *
 * The envelope exists because it *is* the contract: `next` is an opaque cursor and `total`
 * is legitimately absent unless asked for. A bare JSON array could express neither.
 */
final readonly class ProductCollectionResource
{
    public function __construct(
        /** @var list<ProductResource> */
        public array $products,
        /**
         * Cursor for the following page, absent when this is the last one.
         *
         * Its absence is the end-of-collection signal, which is why it is nullable rather
         * than an empty string: a client checks one thing.
         */
        public ?string $next = null,
        /** Present only when `count` asked for it. */
        public ?int $total = null,
        /**
         * Whether `total` is a precise figure or a lower bound, absent whenever `total` is.
         *
         * Published from the start, while it is always true, because adding it later is the
         * breaking change: once clients read `total` as a plain number, telling them it might
         * be a floor is a change of meaning they cannot detect. A flag beside the number
         * rather than an object around it — Elasticsearch's `{value, relation}` shape is more
         * honest but makes every client unwrap a total forever, including the exact case
         * where the relation says nothing. Algolia's `exhaustive` flags are this shape.
         */
        public ?bool $totalIsExact = null,
    ) {
    }
}
