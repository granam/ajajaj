<?php

declare(strict_types=1);

namespace Ajajaj\Pricing\Price;

use Ajajaj\Catalogue\Entity\Money;

/**
 * The answer to "what does this cost, for this customer, right now".
 *
 * Carries gross *and* net rather than one plus a rate, because the two are not
 * interchangeable: a Czech consumer shop quotes VAT-inclusive and picks pleasing gross
 * figures (399 Kč), while B2B expects VAT-exclusive. Only one of the pair is exact —
 * the other is derived and rounded — so which one was chosen must travel with the price
 * rather than be guessed by the caller.
 *
 * Also carries the original price when one applies, because a discount is only meaningful
 * next to what it replaced: the storefront shows a struck-through price, and the audit
 * found six marketing flags driven by exactly this.
 */
final readonly class ResolvedPrice
{
    public function __construct(
        public Money $gross,
        public Money $net,
        /** The VAT rate applied, as a percentage: 21.0 for the Czech standard rate. */
        public float $taxRate,
        /** Which of the pair the merchant actually entered; the other is derived. */
        public PriceBasis $basis,
        /** What this price replaced, when a promotion or group price applies. */
        public ?Money $originalGross = null,
        /** When a validity window applies, so the API can expose a countdown. */
        public ?\DateTimeImmutable $validUntil = null,
    ) {
    }

    public function isDiscounted(): bool
    {
        return $this->originalGross !== null
            && !$this->originalGross->equals($this->gross);
    }

    /**
     * The amount a customer of this kind expects to see. Consumers are quoted gross in
     * the Czech market; B2B is quoted net. Callers should not re-derive this rule.
     */
    public function forDisplay(bool $taxInclusive): Money
    {
        return $taxInclusive ? $this->gross : $this->net;
    }
}
