<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Translation;

use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Translation\Exceptions\ProductLacksTranslation;

/**
 * Resolves along the locale chain: requested → its parent → the shop default.
 *
 * Two hops, not a recursive walk. Shopware's equivalent is literally
 * `$value[$lang] = $value[$fallback] ?? $value[SYSTEM]`, and stopping there keeps the cost
 * fixed and the outcome explainable — "why is this Czech?" has one answer, not a path.
 */
readonly class LocaleChainTranslationResolver implements TranslationResolver
{
    public function __construct(
        private ServedLocales $servedLocales,
        private string $defaultLocale,
    ) {}

    public function resolve(Product $product, string $locale): ResolvedTranslation
    {
        foreach ($this->candidatesFor($locale) as $candidate) {
            $translation = $product->getTranslation($candidate);

            if ($translation !== null) {
                return new ResolvedTranslation($translation, $locale, $candidate);
            }
        }

        throw new ProductLacksTranslation($product->getCode(), $locale);
    }

    /**
     * @return list<string> the locale, then its parent, then the shop default — deduplicated
     *                     and in that order
     */
    private function candidatesFor(string $locale): array
    {
        $candidates = [$locale];

        $parent = ($this->servedLocales->all()[$locale] ?? null)?->getParent()?->getCode();

        if ($parent !== null) {
            $candidates[] = $parent;
        }

        $candidates[] = $this->defaultLocale;

        return \array_values(\array_unique($candidates));
    }
}
