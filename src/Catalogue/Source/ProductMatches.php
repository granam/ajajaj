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
     * @param list<string> $ids       product UUIDs, in the requested order
     * @param string|null  $nextAfter cursor for the following page; null when this is the last
     * @param int|null     $total     present only when the client asked for a count
     */
    public function __construct(
        private array $ids,
        public ?string $nextAfter = null,
        public ?int $total = null,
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
