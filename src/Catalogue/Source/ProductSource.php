<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Source;

/**
 * Answers "which products match this?" — and nothing else.
 *
 * Returns identifiers, not entities. Taken from Shopware, which disables `_source` on its
 * index and hydrates from the database afterwards: a stale index can then produce a wrong
 * ordering or a wrong count, but it can never display a stale price. It also keeps the
 * seam narrow — a source that returned entities would need to know about hydration,
 * translations and price resolution, and each implementation would get them subtly
 * differently.
 *
 * No Doctrine type appears in this contract. That is what makes an OpenSearch
 * implementation a new class rather than a rewrite — and it is exactly where Sylius's
 * repositories leak, declaring `createListQueryBuilder(): QueryBuilder` so that nothing
 * but Doctrine can ever satisfy them (docs/data-sources.md).
 */
interface ProductSource
{
    public function matching(Criteria $criteria): ProductMatches;
}
