<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Translation;

use Ajajaj\Catalogue\Entity\Locale;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Translation\Exception\NoTranslation;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Resolves along the locale chain: requested → its parent → the shop default.
 *
 * Two hops, not a recursive walk. Shopware's equivalent is literally
 * `$value[$lang] = $value[$fallback] ?? $value[SYSTEM]`, and stopping there keeps the cost
 * fixed and the outcome explainable — "why is this Czech?" has one answer, not a path.
 */
final class LocaleChainTranslationResolver implements TranslationResolver
{
    /** @var array<string, Locale>|null */
    private ?array $locales = null;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly string $defaultLocale,
    ) {
    }

    public function resolve(Product $product, string $locale): ResolvedTranslation
    {
        foreach ($this->candidatesFor($locale) as $candidate) {
            $translation = $product->getTranslation($candidate);

            if ($translation !== null) {
                return new ResolvedTranslation($translation, $locale, $candidate);
            }
        }

        throw new NoTranslation($product->getCode(), $locale);
    }

    /**
     * @return list<string> the locale, then its parent, then the shop default — deduplicated
     *                     and in that order
     */
    private function candidatesFor(string $locale): array
    {
        $candidates = [$locale];

        $parent = ($this->locales()[$locale] ?? null)?->getParent()?->getCode();

        if ($parent !== null) {
            $candidates[] = $parent;
        }

        $candidates[] = $this->defaultLocale;

        return \array_values(\array_unique($candidates));
    }

    /**
     * The locale table is tiny and changes almost never, so it is loaded once per request
     * rather than queried per product — resolving a page of 60 products otherwise costs 60
     * identical lookups.
     *
     * Cached per instance, not statically: under FrankenPHP worker mode the kernel is
     * resident, and a static would hold one shop's locale table across every later request.
     *
     * @return array<string, Locale>
     */
    private function locales(): array
    {
        if ($this->locales === null) {
            $this->locales = [];

            foreach ($this->entityManager->getRepository(Locale::class)->findAll() as $locale) {
                $this->locales[$locale->getCode()] = $locale;
            }
        }

        return $this->locales;
    }
}
