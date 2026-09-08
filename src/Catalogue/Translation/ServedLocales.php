<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Translation;

use Ajajaj\Catalogue\Entity\Locale;

/**
 * The locales this shop serves, and what each falls back to.
 *
 * One reader of the locale table rather than one per consumer: the resolver walks the
 * parent chain and the negotiator matches `Accept-Language` against the same rows, and two
 * caches of one table go stale independently — a request could then be negotiated against
 * locales the chain no longer knows.
 */
interface ServedLocales
{
    /** @return array<string, Locale> keyed by locale code */
    public function all(): array;

    /** @return list<string> for matching against what a client asked for */
    public function codes(): array;
}
