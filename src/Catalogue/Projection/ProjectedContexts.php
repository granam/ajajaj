<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Projection;

use Ajajaj\Pricing\Price\PriceContext;

/**
 * Which contexts a projection has to cover — the cross-product that must be materialised.
 *
 * Enumerated by a service rather than derived inside the projector, because the answer is a
 * fact about the shop's configuration: which currencies it prices in today, which customer
 * groups exist, which countries it serves. A projector that guessed would either miss a
 * coordinate a client can ask for, or write rows nobody will ever read.
 *
 * **This is where the combinatorics live, and where a cap would go.** P0 enumerates one
 * currency, so the product is one context and the fan-out is one call per variant. When
 * groups and countries arrive the product grows here, visibly, in the one place that can be
 * measured — rather than as an emergent property of a loop somewhere.
 *
 * If a cap ever becomes necessary it must **refuse**, not truncate. Shopware caps its
 * accessor fan-out at `dal.max_rule_prices` with an `array_slice` and a `logger->warning()`
 * and then continues, so past the cap its listing sorts over the first 100 rules while the
 * product page resolves over all of them — identical complete stored data, two different
 * answers, no test covering the branch (docs/projection.md).
 */
interface ProjectedContexts
{
    /**
     * Every pricing context the projection must cover.
     *
     * @return list<PriceContext>
     */
    public function priceContexts(): array;
}
