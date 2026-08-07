<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Source;

/**
 * A client asked to sort or filter by something this source does not offer.
 *
 * Refused by name rather than ignored: silently dropping an unknown filter returns the
 * whole catalogue where the client expected a subset, and it looks like a working request.
 */
final class UnknownCriteriaField extends \InvalidArgumentException
{
}
