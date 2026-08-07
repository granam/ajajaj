<?php

declare(strict_types=1);

namespace Ajajaj\Pipeline;

use Ajajaj\Catalogue\Source\Criteria;
use Ajajaj\Catalogue\Source\ProductMatches;

/**
 * Everything one read request knows, carried through all four stages.
 *
 * This object is the *only* state in the pipeline. Hooks and the runner are stateless
 * services — mandatory under FrankenPHP worker mode, where the kernel is resident and a
 * property on a service outlives the request that set it, into a different customer's
 * request (CLAUDE.md).
 *
 * Each stage fills in the next field. Reading a field before its stage has run is a
 * programming error, and the getters say so rather than returning null and letting a
 * missing result surface three layers later as an empty page.
 */
final class PipelineContext
{
    private ?ProductMatches $matches = null;

    /** @var list<object>|null */
    private ?array $resources = null;

    private bool $deterministic = true;

    public function __construct(
        public readonly Criteria $criteria,
        public readonly string $locale,
        public readonly string $currency,
    ) {
    }

    public function matches(): ProductMatches
    {
        return $this->matches
            ?? throw new \LogicException('The Fetch stage has not run: no source has answered yet.');
    }

    public function setMatches(ProductMatches $matches): void
    {
        $this->matches = $matches;
    }

    /**
     * @return list<object>
     */
    public function resources(): array
    {
        return $this->resources
            ?? throw new \LogicException('The Render stage has not run: no resources have been built yet.');
    }

    /**
     * @param list<object> $resources
     */
    public function setResources(array $resources): void
    {
        $this->resources = $resources;
    }

    /**
     * True only while every hook that has run declared itself deterministic.
     *
     * One-way on purpose: a single non-deterministic hook makes the response uncacheable,
     * and nothing downstream may argue otherwise. Making this a latch rather than a flag
     * removes the ordering question of who sets it last.
     */
    public function isDeterministic(): bool
    {
        return $this->deterministic;
    }

    public function markNonDeterministic(): void
    {
        $this->deterministic = false;
    }
}
