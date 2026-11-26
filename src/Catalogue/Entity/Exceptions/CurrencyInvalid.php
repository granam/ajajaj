<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Entity\Exceptions;

/**
 * Currencies are upper-case ISO 4217 alphabetic codes. Rejecting "czk" or "Kč" at
 * construction keeps the comparison in Money::equals() a plain string match.
 */
class CurrencyInvalid extends \InvalidArgumentException
{
    public function __construct(string $given)
    {
        parent::__construct(\sprintf('Expected a 3-letter upper-case ISO 4217 code, got "%s".', $given));
    }
}
