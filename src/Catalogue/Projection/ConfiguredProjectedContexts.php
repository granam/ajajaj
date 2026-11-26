<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Projection;

use Ajajaj\Pricing\Price\PriceContext;

/**
 * P0's contexts: the currencies the shop is configured for, and nothing else.
 *
 * Customer group, country and validity window are all null, which is exactly what
 * `VariantPriceResolver` can answer — it ignores those dimensions, so enumerating them here
 * would multiply the rows without varying a single value.
 *
 * Each of them arrives as a *different implementation of ProjectedContexts*, alongside the
 * resolver that starts distinguishing them. The pairing is the point: a dimension that the
 * resolver ignores and the contexts enumerate is wasted rows, and one the resolver honours
 * and the contexts omit is a filter that silently cannot find anything.
 */
readonly class ConfiguredProjectedContexts implements ProjectedContexts
{
    /**
     * @param list<string> $currencies
     */
    public function __construct(
        private array $currencies,
    ) {}

    public function priceContexts(): array
    {
        return \array_map(
            static fn(string $currency): PriceContext => new PriceContext(currency: $currency),
            $this->currencies,
        );
    }
}
