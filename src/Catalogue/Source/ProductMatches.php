<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Source;

/**
 * The identifiers a source matched, plus what is needed to page onward.
 *
 * @template-implements \IteratorAggregate<int, string>
 */
final readonly class ProductMatches implements \IteratorAggregate, \Countable
{
    /**
     * @param list<string> $ids          product UUIDs, in the requested order
     * @param string|null  $nextAfter    cursor for the following page; null when this is the last
     * @param int|null     $total        present only when the client asked for a count
     * @param bool|null    $totalIsExact whether `$total` is a precise figure or a lower bound. Null
     *                                   whenever `$total` is: a claim about a number that was never
     *                                   produced says nothing. A source that estimates — a
     *                                   `reltuples` probe, a search engine capping its count — must
     *                                   report false, so that the answer's precision travels with
     *                                   the answer rather than being inferred from which mode was
     *                                   requested
     */
    public function __construct(
        private array $ids,
        public ?string $nextAfter = null,
        public ?int $total = null,
        public ?bool $totalIsExact = null,
    ) {
    }

    /**
     * @return list<string>
     */
    public function ids(): array
    {
        return $this->ids;
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->ids);
    }

    public function count(): int
    {
        return \count($this->ids);
    }
}
