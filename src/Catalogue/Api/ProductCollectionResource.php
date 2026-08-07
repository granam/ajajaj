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
    ) {
    }
}
