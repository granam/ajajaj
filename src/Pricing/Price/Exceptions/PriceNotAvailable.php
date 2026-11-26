<?php

declare(strict_types=1);

namespace Ajajaj\Pricing\Price\Exceptions;

/**
 * No price could be resolved. Raised rather than returning null because an unpriceable
 * product is not a display problem to paper over — it is either a data gap the merchant
 * must fix or a currency the shop does not serve, and both should be loud.
 */
class PriceNotAvailable extends \RuntimeException
{
    public function __construct(string $sku, string $currency)
    {
        parent::__construct(\sprintf('No price for variant "%s" in %s.', $sku, $currency));
    }
}
