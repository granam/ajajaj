<?php

declare(strict_types=1);

namespace Ajajaj\Pricing\Price;

/**
 * Everything that can vary a price, in one object.
 *
 * This exists so that adding a pricing dimension is not a signature change across every
 * caller. A resolver that ignores a dimension today keeps working when that dimension
 * starts to matter; only the resolver changes, not the call sites.
 *
 * Dimensions are nullable and unused ones are simply not consulted. That is deliberate:
 * P0 resolves on currency alone, and the rest are here because the audit established
 * they are coming — customer group (Velkoobchod is live), validity windows (a countdown
 * add-on is live), country (Poland and Germany are stated markets).
 */
final readonly class PriceContext
{
    public function __construct(
        public string $currency,
        /** Resolves group price lists. Null means an anonymous or ungrouped customer. */
        public ?string $customerGroup = null,
        /** ISO 3166-1 alpha-2. Selects the VAT rate once more than one country is served. */
        public ?string $country = null,
        /**
         * The moment the price is asked for, not "now": a preview of tomorrow's promotion
         * and a backdated invoice both need a price that is not the current one.
         */
        public ?\DateTimeImmutable $at = null,
    ) {
    }

    public function withCurrency(string $currency): self
    {
        return new self($currency, $this->customerGroup, $this->country, $this->at);
    }
}
