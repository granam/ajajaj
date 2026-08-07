<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Source;

/**
 * Whether the client wants a total, and how badly.
 *
 * Default None, because COUNT(*) over a filtered catalogue is expensive and most callers
 * never read the number. Vendure's non-nullable totalItems forces the count on every
 * request forever; Shopware makes it tri-state and defaults to none. This is the latter.
 */
enum CountMode: string
{
    case None = 'none';
    /** A cheap upper-bound probe — "1000+ results" — without a full count. */
    case Estimate = 'estimate';
    case Exact = 'exact';
}
