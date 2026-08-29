<?php

declare(strict_types=1);

namespace Ajajaj\Ordering;

/**
 * One listener's declared position on one event, read off its service tag.
 *
 * The name is not the service id, for the reason it is not for decorators or hooks: an id is
 * a deployment detail, while the name is what another listener's constraint says and must
 * survive a rename.
 */
final readonly class OrderedListener implements RelativelyOrdered
{
    /**
     * @param list<string> $after
     * @param list<string> $before
     */
    public function __construct(
        public string $serviceId,
        public string $event,
        public ?string $method,
        private string $name,
        private array $after,
        private array $before,
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function after(): array
    {
        return $this->after;
    }

    public function before(): array
    {
        return $this->before;
    }

    public function describe(): string
    {
        return \sprintf('the service "%s"', $this->serviceId);
    }

    /**
     * The same listener with anchor names dropped from its constraints.
     *
     * An anchor names a listener outside the graph being sorted — one we do not own and
     * cannot reorder — so it bounds the *numbers* rather than taking a place in the sequence.
     * The sort must not see it, or it refuses a name nothing in the graph declares; the pass
     * reads the anchors separately, off the original.
     */
    public function withoutAnchors(): self
    {
        $isOurs = static fn(string $name): bool => ListenerAnchor::tryFrom($name) === null;

        return new self(
            $this->serviceId,
            $this->event,
            $this->method,
            $this->name,
            \array_values(\array_filter($this->after, $isOurs)),
            \array_values(\array_filter($this->before, $isOurs)),
        );
    }
}
