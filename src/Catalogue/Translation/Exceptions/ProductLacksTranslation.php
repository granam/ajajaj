<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Translation\Exceptions;

/**
 * A product has no translation in the requested locale, its parent, or the shop default.
 * Raised rather than returning null because a product without a name cannot be displayed
 * or sold — it is a data gap someone must fix, and silence turns it into a blank page.
 */
class ProductLacksTranslation extends \RuntimeException
{
    public function __construct(string $productCode, string $locale)
    {
        parent::__construct(\sprintf(
            'Product "%s" has no translation for "%s", its parent locale, or the shop default.',
            $productCode,
            $locale,
        ));
    }
}
