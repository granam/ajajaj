<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Translation;

use Ajajaj\Catalogue\Entity\ProductTranslation;

/**
 * A translation plus the locale it actually came from.
 *
 * The second half is the point. Every core surveyed falls back silently, which makes a
 * half-translated catalogue look finished — every product has a name, and nobody notices
 * the Polish shop is showing Czech until a customer does. Carrying the source locale is
 * what lets the API disclose it (docs/product-model.md).
 */
final readonly class ResolvedTranslation
{
    public function __construct(
        public ProductTranslation $translation,
        /** The locale asked for. */
        public string $requestedLocale,
        /** The locale that actually supplied the text. */
        public string $actualLocale,
    ) {
    }

    public function isFallback(): bool
    {
        return $this->requestedLocale !== $this->actualLocale;
    }
}
