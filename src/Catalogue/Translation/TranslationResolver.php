<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Translation;

use Ajajaj\Catalogue\Entity\Product;

/**
 * Resolves a product's translation for a locale, following the fallback chain and
 * reporting where it landed.
 *
 * Separate from the entity on purpose: resolution needs the locale tree, which is
 * database state the entity has no business holding, and the caller needs to learn which
 * locale answered so the response can disclose it.
 */
interface TranslationResolver
{
    /**
     * @throws Exceptions\ProductLacksTranslation when neither the locale, its parent, nor the shop
     *                                 default has one — a product with no name at all is
     *                                 a data error, not something to paper over.
     */
    public function resolve(Product $product, string $locale): ResolvedTranslation;
}
