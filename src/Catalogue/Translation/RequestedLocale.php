<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Translation;

use Symfony\Component\HttpFoundation\Request;

/**
 * Which locale a request asked for, expressed as a locale this shop knows.
 *
 * A seam rather than a helper: negotiating against the served locales needs the locale
 * table, so a deployment reading its locales from somewhere else — a per-tenant list, a
 * static configuration — re-points this and the three call sites are unchanged.
 */
interface RequestedLocale
{
    /**
     * A locale code as the `locale` table spells it, or the shop default when the request
     * named nothing this shop serves.
     */
    public function of(?Request $request): string;
}
