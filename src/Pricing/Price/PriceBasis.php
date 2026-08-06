<?php

declare(strict_types=1);

namespace Ajajaj\Pricing\Price;

/**
 * Which side of the VAT calculation the merchant entered, and therefore which one is
 * exact. Rounding makes this matter: 399 Kč gross at 21% is 329.752… net, and 330 net is
 * 399.30 gross. Storing the wrong one turns a deliberate price into a drifting one.
 */
enum PriceBasis: string
{
    case Gross = 'gross';
    case Net = 'net';
}
