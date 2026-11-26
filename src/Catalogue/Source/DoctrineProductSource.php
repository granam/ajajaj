<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Source;

use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Entity\ProductVariant;
use Ajajaj\Catalogue\Projection\ProjectionRow;
use Ajajaj\Catalogue\Source\Exceptions\CriteriaFieldUnknown;
use Ajajaj\Catalogue\Source\Exceptions\CursorInvalid;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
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
readonly class DoctrineProductSource implements ProductSource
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
     * passthrough.
     *
     * A resolved value is filtered through `Criteria::filterByResolved()` instead, against
     * the projection a projector materialised from the resolver's own answer — a separate
     * vocabulary precisely so the two cannot be confused here (docs/projection.md).
     */
    private const array SORTABLE = [
        'code' => 'product.code',
        'createdAt' => 'product.createdAt',
    ];

    private const array FILTERABLE = [
        'code' => 'product.code',
    ];

    private const string CURSOR_ORDERING = 'sort';

    private const string CURSOR_VALUES = 'values';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {}

    public function matching(Criteria $criteria): ProductMatches
    {
        $sorting = $this->tiebrokenSorting($criteria);

        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('product.id', 'product.code', 'product.createdAt')
            ->from(Product::class, 'product');

        foreach ($criteria->filters() as $field => $value) {
            $column = self::FILTERABLE[$field]
                ?? throw CriteriaFieldUnknown::filter($field, \array_keys(self::FILTERABLE));

            $queryBuilder
                ->andWhere(\sprintf('%s = :filter_%s', $column, $field))
                ->setParameter('filter_' . $field, $value);
        }

        $this->applyResolvedFilters($queryBuilder, $criteria);

        foreach ($sorting as $sort) {
            $queryBuilder->addOrderBy(
                self::SORTABLE[$sort->field]
                    ?? throw CriteriaFieldUnknown::sort($sort->field, \array_keys(self::SORTABLE)),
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
     * Constrains the page to products with a variant whose *projected* value matches.
     *
     * **An EXISTS subquery per filter, never a join**, and the choice is load-bearing three
     * times over. A join multiplies a product by its matching variants, so a two-variant
     * product in range appears twice in the page and twice in `countMode=exact` — the cheap
     * mistake this issue's sibling warned about. `EXISTS` asks a yes/no question about the
     * set instead, so a product appears once however many variants match.
     *
     * It also decides the multi-variant semantic deliberately: **any variant matching makes
     * the product match.** That is what a shopper means by "products under 500" — one they
     * can buy for under 500 — and it is the only reading under which narrowing a range can
     * never make a product they already saw disappear for a reason they cannot see.
     *
     * And separate subqueries rather than one is what keeps two filters independent: price
     * in range *and* availability in stock may be satisfied by two different variants, which
     * is again what a shopper means. One subquery constraining both would silently demand a
     * single variant satisfying everything.
     *
     * The projection is joined **only** here. Nothing reads a value out of it — the seam's
     * whole guarantee is that a stale projection may pick the wrong products, never show the
     * wrong number (docs/projection.md).
     */
    private function applyResolvedFilters(\Doctrine\ORM\QueryBuilder $queryBuilder, Criteria $criteria): void
    {
        $resolvedFilters = $criteria->resolvedFilters();

        if ($resolvedFilters === []) {
            return;
        }

        // One instant for every subquery in this request, taken from the clock and bound as
        // a parameter. Never NOW(): a frozen clock in a test cannot reach into the database,
        // PriceContext::$at would be silently overridden, and under worker mode two queries
        // in one request can otherwise observe two different database instants (CLAUDE.md).
        $now = $this->clock->now();

        foreach ($resolvedFilters as $index => $filter) {
            $subQuery = $this->entityManager->createQueryBuilder()
                ->select('1')
                ->from(ProductVariant::class, \sprintf('filtered_variant_%d', $index))
                ->innerJoin(
                    ProjectionRow::class,
                    \sprintf('projection_%d', $index),
                    \Doctrine\ORM\Query\Expr\Join::WITH,
                    \sprintf(
                        'projection_%1$d.variant = filtered_variant_%1$d
                         AND projection_%1$d.field = :projected_field_%1$d
                         AND projection_%1$d.coordinates = :projected_coordinates_%1$d',
                        $index,
                    ),
                )
                ->andWhere(\sprintf('filtered_variant_%d.product = product', $index))
                // The validity window, evaluated at read time rather than projected away.
                // Null on both ends means "always", which is every row today — so the
                // predicate is written to pass a null bound rather than to require one.
                ->andWhere(\sprintf(
                    '(projection_%1$d.validFrom IS NULL OR projection_%1$d.validFrom <= :projection_now)
                     AND (projection_%1$d.validUntil IS NULL OR projection_%1$d.validUntil > :projection_now)',
                    $index,
                ));

            $queryBuilder
                ->setParameter(\sprintf('projected_field_%d', $index), $filter->field->value)
                ->setParameter(\sprintf('projected_coordinates_%d', $index), $filter->coordinates->canonical());

            if ($filter->range !== null) {
                if ($filter->range->minimum !== null) {
                    $subQuery->andWhere(\sprintf('projection_%d.numericValue >= :projected_min_%1$d', $index));
                    $queryBuilder->setParameter(\sprintf('projected_min_%d', $index), $filter->range->minimum);
                }

                if ($filter->range->maximum !== null) {
                    $subQuery->andWhere(\sprintf('projection_%d.numericValue <= :projected_max_%1$d', $index));
                    $queryBuilder->setParameter(\sprintf('projected_max_%d', $index), $filter->range->maximum);
                }
            } else {
                $subQuery->andWhere(\sprintf('projection_%d.textValue IN (:projected_values_%1$d)', $index));
                $queryBuilder->setParameter(\sprintf('projected_values_%d', $index), $filter->anyOf);
            }

            $queryBuilder->andWhere(\sprintf('EXISTS (%s)', $subQuery->getDQL()));
        }

        $queryBuilder->setParameter('projection_now', $now);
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
        // Only reached by a criteria nobody sorted — a hook building its own, or a test. The
        // provider always states a sort, precisely so a client's `direction` has a field to
        // apply to; naming the same constant here is what keeps this fallback from ordering
        // by a different field than the one the API publishes as its default.
        $sorting = $criteria->sorting() ?: [new Sorting(Criteria::DEFAULT_SORT_FIELD)];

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

        $payload = [
            self::CURSOR_ORDERING => self::orderingSignature($sorting),
            self::CURSOR_VALUES => $values,
        ];

        // Opaque on purpose. A cursor that looks like data invites clients to construct
        // one, and then its format is a public contract we can never change.
        return \rtrim(\strtr(\base64_encode(\json_encode($payload, \JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    /**
     * A pair per clause rather than one joined string: a separator makes two orderings
     * collide the first time a field name can contain it, and this comparison is what
     * decides whether a cursor belongs to the page being asked for.
     *
     * @param list<Sorting> $sorting
     *
     * @return list<array{string, string}>
     */
    private static function orderingSignature(array $sorting): array
    {
        return \array_map(
            static fn(Sorting $sort): array => [$sort->field, $sort->direction->value],
            $sorting,
        );
    }

    /**
     * @param list<Sorting> $sorting
     *
     * @return list<string|\DateTimeImmutable>
     */
    private function decodeCursor(string $cursor, array $sorting): array
    {
        $decoded = \base64_decode(\strtr($cursor, '-_', '+/'), strict: false);

        try {
            $payload = \json_decode((string) $decoded, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $malformed) {
            throw new CursorInvalid('The pagination cursor is not readable.', previous: $malformed);
        }

        if (!\is_array($payload)) {
            throw new CursorInvalid('The pagination cursor is not readable.');
        }

        $ordering = $payload[self::CURSOR_ORDERING] ?? null;
        $values = $payload[self::CURSOR_VALUES] ?? null;

        if (!\is_array($ordering) || !\is_array($values)) {
            throw new CursorInvalid('The pagination cursor is not readable.');
        }

        // Comparing the ordering rather than its width, because widths differ only while
        // `code` is both the sole alternative sort field and the tiebreaker appended to
        // every other ordering. A third sortable field ends that, and a same-width cursor
        // then resumes from a position that means something else entirely.
        if ($ordering !== self::orderingSignature($sorting) || \count($values) !== \count($sorting)) {
            throw new CursorInvalid('The pagination cursor does not match the requested ordering.');
        }

        $decodedValues = [];

        foreach ($sorting as $index => $sort) {
            // By position, and never re-indexed: `array_values()` would turn a value the
            // client filed under key 9 into the leading one, so a cursor the encoder could
            // not have written resumes from a position matching its own count.
            $encoded = $values[$index] ?? null;

            // Every value the encoder writes is a string, so anything else is crafted. A
            // nested array reaches the query builder and fails there as a 500, while a
            // null or an object binds and answers a page resuming from nowhere the client
            // asked for. A *string* out of the engine's range is decodeInstant()'s half.
            if (!\is_string($encoded)) {
                throw new CursorInvalid('The pagination cursor is not readable.');
            }

            // JSON carries a NUL byte losslessly and neither layer below tolerates one:
            // libpq truncates the bound parameter there, so the page resumes from a prefix
            // of the value the cursor names, and `createFromFormat()` throws a ValueError
            // before it can report the string as unparsable.
            if (\str_contains($encoded, "\0")) {
                throw new CursorInvalid('The pagination cursor is not readable.');
            }

            $decodedValues[] = $sort->field === 'createdAt'
                ? self::decodeInstant($encoded)
                : $encoded;
        }

        return $decodedValues;
    }

    /**
     * The earliest instant this source will bind.
     *
     * PHP's calendar has a year zero and PostgreSQL's does not — its era runs 1 BC to
     * 1 AD — so `0000-01-01` parses perfectly here and raises a datetime-field-overflow
     * on the way into the query. Refusing it is this class's business rather than the
     * cursor format's: another engine draws the line elsewhere.
     */
    private const int EARLIEST_BINDABLE_YEAR = 1;

    /**
     * Reads back exactly what `encodeCursor()` writes, and refuses everything else.
     *
     * `new \DateTimeImmutable()` would accept `now`, `tomorrow` and `''` as well —
     * expressions relative to the wall clock, so the position a cursor names would move
     * between requests and be read from a clock the project routes through a seam.
     */
    private static function decodeInstant(string $encoded): \DateTimeImmutable
    {
        $instant = \DateTimeImmutable::createFromFormat(\DateTimeInterface::RFC3339_EXTENDED, $encoded);
        $problems = \DateTimeImmutable::getLastErrors();

        // A warning rather than an error is what an out-of-range component gets: month 13
        // silently overflows into the next year and parses, so checking only for `false`
        // accepts an instant the encoder could never have written.
        if ($instant === false || ($problems !== false && $problems['warning_count'] > 0)) {
            throw new CursorInvalid('The pagination cursor is not readable.');
        }

        // The *local* year, which is the one that reaches the database: the column is
        // `timestamp without time zone`, so Doctrine binds the wall-clock string and drops
        // the offset. `0001-01-01T00:00:00+14:00` is year zero in UTC and stores fine.
        if ((int) $instant->format('Y') < self::EARLIEST_BINDABLE_YEAR) {
            throw new CursorInvalid('The pagination cursor is not readable.');
        }

        return $instant;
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

        // The same predicate as the page query, so a filtered count counts filtered rows.
        // Building it separately here is what let the two drift, so both go through one
        // method rather than two copies that agree today.
        $this->applyResolvedFilters($queryBuilder, $criteria);

        return (int) $queryBuilder->getQuery()->getSingleScalarResult();
    }
}
