<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Source;

use Ajajaj\Catalogue\Entity\Product;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The default source: PostgreSQL through Doctrine.
 *
 * Selects identifiers only — never entities — so that a stale index can never yield a
 * stale price, and so the OpenSearch implementation that replaces this one has the same
 * narrow job (docs/data-sources.md).
 *
 * Pagination is keyset, not offset. OFFSET forces the database to walk and discard every
 * skipped row, so page 500 costs 500 pages of work; worse, a row inserted while a client
 * pages shifts every subsequent page, silently duplicating one row and hiding another.
 * A keyset cursor is stable under concurrent writes and costs the same on page 500 as on
 * page 1.
 */
final readonly class DoctrineProductSource implements ProductSource
{
    /**
     * Which criteria fields may be sorted or filtered, mapped to entity properties.
     *
     * An allow-list rather than passing the field through: an unchecked field name reaches
     * DQL, and a client could both probe the schema and sort by an unindexed column. Both
     * are refused by name below.
     *
     * **Only stored facts belong in these maps.** `code` and `createdAt` qualify: nothing
     * resolves them, so the column is the answer. `price` and `available` do not — a
     * resolver owns each, the column is merely its input, and mapping one here would make
     * this listing disagree with the product page as soon as that resolver stops being a
     * passthrough. Filtering on a resolved value means materialising the resolver's answer;
     * see the filtering rule in CLAUDE.md.
     */
    private const array SORTABLE = [
        'code' => 'product.code',
        'createdAt' => 'product.createdAt',
    ];

    private const array FILTERABLE = [
        'code' => 'product.code',
    ];

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    public function matching(Criteria $criteria): ProductMatches
    {
        $sorting = $this->tiebrokenSorting($criteria);

        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('product.id', 'product.code', 'product.createdAt')
            ->from(Product::class, 'product');

        foreach ($criteria->filters() as $field => $value) {
            $column = self::FILTERABLE[$field]
                ?? throw UnknownCriteriaField::filter($field, \array_keys(self::FILTERABLE));

            $queryBuilder
                ->andWhere(\sprintf('%s = :filter_%s', $column, $field))
                ->setParameter('filter_' . $field, $value);
        }

        foreach ($sorting as $sort) {
            $queryBuilder->addOrderBy(
                self::SORTABLE[$sort->field]
                    ?? throw UnknownCriteriaField::sort($sort->field, \array_keys(self::SORTABLE)),
                $sort->direction->value,
            );
        }

        $this->applyCursor($queryBuilder, $criteria, $sorting);

        // One row more than asked for: if it comes back, there is a next page. Asking the
        // database "is there more?" this way costs nothing, where a second COUNT query
        // would cost a full scan to answer a yes/no question.
        /** @var list<array<string, mixed>> $rows */
        $rows = $queryBuilder
            ->setMaxResults($criteria->limit() + 1)
            ->getQuery()
            ->getArrayResult();

        $hasMore = \count($rows) > $criteria->limit();
        $rows = \array_slice($rows, 0, $criteria->limit());

        $total = $this->countIfAsked($criteria);

        return new ProductMatches(
            ids: \array_map(
                static function (array $row): string {
                    // A Uuid object, not a string: the id column is mapped, so Doctrine
                    // hydrates it even in an array result.
                    $id = $row['id'] ?? null;
                    \assert($id instanceof Uuid);

                    return (string) $id;
                },
                $rows,
            ),
            nextAfter: $hasMore && $rows !== [] ? $this->encodeCursor(\end($rows), $sorting) : null,
            total: $total,
            // Always exact when there is a total at all, because this implementation runs a
            // real COUNT for both `estimate` and `exact` (see countIfAsked). Reported rather
            // than assumed: an implementation that probes reltuples or reads a capped engine
            // count answers false here, and no caller changes.
            totalIsExact: $total === null ? null : true,
        );
    }

    /**
     * Appends a unique tiebreaker to whatever the client asked for.
     *
     * Without it, keyset paging is simply wrong: order by `createdAt` alone and any two
     * products sharing a timestamp have no defined order between them, so the cursor
     * cannot say which of them the page ended on. Rows then repeat or vanish between
     * pages. `code` is unique, so appending it makes every ordering total.
     *
     * @return list<Sorting>
     */
    private function tiebrokenSorting(Criteria $criteria): array
    {
        $sorting = $criteria->sorting() ?: [new Sorting('createdAt')];

        foreach ($sorting as $sort) {
            if ($sort->field === 'code') {
                return $sorting;
            }
        }

        $sorting[] = new Sorting('code', \end($sorting)->direction);

        return $sorting;
    }

    /**
     * The keyset predicate: "everything ordered strictly after this row".
     *
     * For a single sort this is `field > :value`. For several it is the lexicographic
     * expansion — equal on the first N, greater on the N+1th — which is what makes paging
     * correct when the leading column has duplicates.
     *
     * @param list<Sorting> $sorting
     */
    private function applyCursor(
        \Doctrine\ORM\QueryBuilder $queryBuilder,
        Criteria $criteria,
        array $sorting,
    ): void {
        $cursor = $criteria->after();

        if ($cursor === null) {
            return;
        }

        $values = $this->decodeCursor($cursor, $sorting);

        $alternatives = [];

        foreach ($sorting as $index => $sort) {
            $conditions = [];

            for ($earlier = 0; $earlier < $index; ++$earlier) {
                $conditions[] = \sprintf(
                    '%s = :cursor_%d',
                    self::SORTABLE[$sorting[$earlier]->field],
                    $earlier,
                );
            }

            $conditions[] = \sprintf(
                '%s %s :cursor_%d',
                self::SORTABLE[$sort->field],
                $sort->direction === SortDirection::Ascending ? '>' : '<',
                $index,
            );

            $alternatives[] = '(' . \implode(' AND ', $conditions) . ')';
        }

        $queryBuilder->andWhere('(' . \implode(' OR ', $alternatives) . ')');

        foreach ($sorting as $index => $sort) {
            $queryBuilder->setParameter('cursor_' . $index, $values[$index]);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param list<Sorting>        $sorting
     */
    private function encodeCursor(array $row, array $sorting): string
    {
        $values = [];

        foreach ($sorting as $sort) {
            $value = $row[$sort->field] ?? null;

            if ($value instanceof \DateTimeInterface) {
                $values[] = $value->format(\DateTimeInterface::RFC3339_EXTENDED);

                continue;
            }

            if (!\is_scalar($value)) {
                throw new \LogicException(\sprintf(
                    'Cannot build a cursor from %s "%s": a sort field must be scalar or a date.',
                    \get_debug_type($value),
                    $sort->field,
                ));
            }

            $values[] = (string) $value;
        }

        // Opaque on purpose. A cursor that looks like data invites clients to construct
        // one, and then its format is a public contract we can never change.
        return \rtrim(\strtr(\base64_encode(\json_encode($values, \JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    /**
     * @param list<Sorting> $sorting
     *
     * @return list<mixed>
     */
    private function decodeCursor(string $cursor, array $sorting): array
    {
        $decoded = \base64_decode(\strtr($cursor, '-_', '+/'), strict: false);

        try {
            $values = \json_decode((string) $decoded, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $malformed) {
            throw new InvalidCursor('The pagination cursor is not readable.', previous: $malformed);
        }

        if (!\is_array($values) || \count($values) !== \count($sorting)) {
            // A cursor is only meaningful against the ordering that produced it. Changing
            // `sort` mid-pagination and keeping the old cursor would otherwise resume from
            // a position that means something else entirely.
            throw new InvalidCursor('The pagination cursor does not match the requested ordering.');
        }

        foreach ($sorting as $index => $sort) {
            if ($sort->field === 'createdAt') {
                $encoded = $values[$index];
                \assert(\is_string($encoded));

                $values[$index] = new \DateTimeImmutable($encoded);
            }
        }

        return \array_values($values);
    }

    private function countIfAsked(Criteria $criteria): ?int
    {
        if ($criteria->countMode() === CountMode::None) {
            return null;
        }

        // Estimate and Exact are the same query today, because at this catalogue's size a
        // COUNT is cheap and a planner estimate would be less accurate for no gain. The
        // distinction stays in the contract so that adding a reltuples-based estimate later
        // changes no caller.
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('COUNT(product.id)')
            ->from(Product::class, 'product');

        foreach ($criteria->filters() as $field => $value) {
            $queryBuilder
                ->andWhere(\sprintf('%s = :filter_%s', self::FILTERABLE[$field], $field))
                ->setParameter('filter_' . $field, $value);
        }

        return (int) $queryBuilder->getQuery()->getSingleScalarResult();
    }
}
