<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Code;

/**
 * Produces a product code or a variant SKU when nobody supplies one.
 *
 * A small shop should not have to invent identifiers to sell something, and a shop with
 * an ERP already has them. So the code is *always present* and *sometimes chosen* — this
 * covers the first case without getting in the way of the second.
 *
 * Deliberately an interface: a shop with an existing numbering scheme replaces the
 * implementation rather than editing the entity, and codes are exactly the kind of thing
 * a merchant has opinions about.
 */
interface CodeGenerator
{
    /**
     * @param string $prefix distinguishes the sequence a code is drawn from, so products
     *                       and variants do not share numbering
     */
    public function generate(string $prefix): string;
}
