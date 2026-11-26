<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Entity;

use Ajajaj\Catalogue\Entity\Exceptions\CurrencyInvalid;
use Doctrine\ORM\Mapping as ORM;

/**
 * An amount in minor units, with its currency. Never a float: 470.00 Kč is 47000 haléřů,
 * and binary floating point cannot represent a tenth exactly, so money arithmetic done in
 * float drifts by cents that later refuse to reconcile against an invoice.
 *
 * Embedded rather than a separate table — a price has no identity of its own, and
 * embedding keeps `WHERE price_amount < ?` a plain indexed column comparison.
 *
 * This is a placeholder for the real pricing model. The audit established that a product
 * does not have *a* price: it has one per currency, customer group and validity window
 * (Velkoobchod is live, three currencies are live, and the countdown add-on proves
 * validity windows are customer-visible). That model is P3; this single amount is what
 * P0 needs, and it is deliberately shaped so the eventual scoped price can wrap it.
 */
#[ORM\Embeddable]
readonly class Money
{
    public function __construct(
        /** Minor units — haléře for CZK, cents for EUR. */
        #[ORM\Column(type: 'bigint')]
        public int $amount,
        #[ORM\Column(length: 3)]
        public string $currency,
    ) {
        // Matched against A-Z explicitly rather than checked with strtoupper()/strlen():
        // both are byte-based, and "Kč" is three bytes of two characters, so it passes a
        // naive length check and is unchanged by an ASCII upper-casing.
        if (\preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new CurrencyInvalid($currency);
        }
    }

    public function equals(self $other): bool
    {
        return $this->amount === $other->amount
            && $this->currency === $other->currency;
    }
}
