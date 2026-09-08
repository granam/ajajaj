<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Source;

/**
 * What is being asked for, in the API's vocabulary rather than the storage layer's.
 *
 * Deliberately mutable: Resolve-stage listeners add and rewrite criteria, and a plugin
 * narrowing a catalogue for a customer group has to be able to. Immutability here would
 * mean every listener returning a copy, which reads worse and buys nothing — the object
 * lives for one request and is never shared.
 *
 * Names *fields*, never columns. A source translates these into DQL or an OpenSearch
 * query; nothing here knows which will answer.
 */
final class Criteria
{
    /**
     * The page size a client that named none gets, and the largest it may ask for. Here
     * rather than in the API layer because this is where they take effect — the provider
     * enforces them and the published schema advertises them, and independent copies would
     * disagree the first time one was changed, leaving the documented contract describing a
     * ceiling the endpoint no longer has.
     */
    public const int DEFAULT_LIMIT = 30;

    public const int MAXIMUM_LIMIT = 100;

    /**
     * The field a page is ordered by when the client names none.
     *
     * Beside DEFAULT_LIMIT for the same reason, and worth naming because three places have
     * to agree on it: the provider applies a client's `direction` to it when no field was
     * given, the source falls back to it for a criteria nobody sorted, and the published
     * schema advertises it as the `sort` default. Written as a literal in each, they agree
     * only for as long as nobody changes one — and the way that failure shows is a
     * direction applied to a different field than the one the page is ordered by.
     */
    public const string DEFAULT_SORT_FIELD = 'createdAt';

    /** @var array<string, scalar> */
    private array $filters = [];

    /** @var list<ResolvedFilter> */
    private array $resolvedFilters = [];

    /** @var list<Sorting> */
    private array $sorting = [];

    public function __construct(
        private int $limit = self::DEFAULT_LIMIT,
        /**
         * Keyset cursor: the last row of the previous page, encoded. Null for the first
         * page. Not an offset — see KeysetPage for why.
         */
        private readonly ?string $after = null,
        private readonly CountMode $countMode = CountMode::None,
    ) {}

    public function filterBy(string $field, string|int|float|bool $value): void
    {
        $this->filters[$field] = $value;
    }

    /**
     * @return array<string, scalar>
     */
    public function filters(): array
    {
        return $this->filters;
    }

    /**
     * Filters on a value a resolver produced, rather than on a stored column.
     *
     * A separate vocabulary from `filterBy()` on purpose, and the separation is the point:
     * a stored fact is answered by the column, while a resolved value is only ever answered
     * by whatever the projector materialised — at a *coordinate*, since the same variant has
     * a different resolved price per currency. `filterBy()` has nowhere to put that
     * coordinate, and overloading it would make the two indistinguishable to a source that
     * must treat them differently (docs/projection.md).
     *
     * Still names a field and never a column: which engine holds the projection is the
     * source's business.
     */
    public function filterByResolved(ResolvedFilter $filter): void
    {
        $this->resolvedFilters[] = $filter;
    }

    /**
     * A list rather than a map keyed by field: a client may constrain one field twice —
     * two separate price bands, or the same field at two coordinates — and a map would
     * silently keep only the last.
     *
     * @return list<ResolvedFilter>
     */
    public function resolvedFilters(): array
    {
        return $this->resolvedFilters;
    }

    public function sortBy(string $field, SortDirection $direction = SortDirection::Ascending): void
    {
        $this->sorting[] = new Sorting($field, $direction);
    }

    /**
     * An ordered list, never a map: sort order is significant, and a JSON object's key
     * order is not a contract in any language that will call this API.
     *
     * @return list<Sorting>
     */
    public function sorting(): array
    {
        return $this->sorting;
    }

    public function limit(): int
    {
        return $this->limit;
    }

    public function withLimit(int $limit): void
    {
        $this->limit = $limit;
    }

    public function after(): ?string
    {
        return $this->after;
    }

    public function countMode(): CountMode
    {
        return $this->countMode;
    }
}
