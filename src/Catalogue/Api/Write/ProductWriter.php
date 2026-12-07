<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\Write;

use Ajajaj\Catalogue\Entity\Product;

/**
 * Applies a patch to a product, or builds a new one from it.
 *
 * Separate from the state processor because what merge-patch *means* for a product is domain
 * knowledge, while wiring an HTTP operation to it is API Platform's. The bulk import
 * (docs/priorities.md) applies the same semantics per row and will use this rather than
 * reproduce it — which is the property that keeps the two write paths from disagreeing about
 * omission, the failure this whole contract exists to prevent.
 */
interface ProductWriter
{
    /**
     * @throws \Throwable&\Ajajaj\Api\Problem\ProvidesApiProblem when the patch names an unknown
     *                                                           member, holds a value of the
     *                                                           wrong type, or produces a
     *                                                           product that fails validation
     */
    public function create(ProductWrite $write): Product;

    /**
     * Applies only what the patch names. An omitted member leaves the product as it was; a
     * member sent as `null` clears it where the column is nullable and is refused where it
     * is not.
     *
     * @throws \Throwable&\Ajajaj\Api\Problem\ProvidesApiProblem
     */
    public function apply(ProductWrite $write, Product $product): Product;

    /**
     * Makes the product what create() would build from the same body, at its existing code: an
     * omitted member takes the value a new product gets, and what has none is refused. Only the
     * default variant is written; any other is left as it is.
     *
     * @throws \Throwable&\Ajajaj\Api\Problem\ProvidesApiProblem
     */
    public function replace(ProductWrite $write, Product $product): Product;
}
