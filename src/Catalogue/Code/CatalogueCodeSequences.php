<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Code;

/**
 * The catalogue draws product codes from one sequence.
 *
 * `product` is the prefix `ProductFactory` passes; a variant borrows the product's code as
 * its SKU today, so it has no numbering of its own to declare.
 */
final readonly class CatalogueCodeSequences implements DeclaresCodeSequences
{
    public function codeSequencePrefixes(): array
    {
        return ['product'];
    }
}
