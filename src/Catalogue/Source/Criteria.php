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
    /** @var array<string, scalar> */
    private array $filters = [];

    /** @var list<Sorting> */
    private array $sorting = [];

    public function __construct(
        private int $limit = 30,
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
