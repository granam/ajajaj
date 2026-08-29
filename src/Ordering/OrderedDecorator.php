<?php

declare(strict_types=1);

namespace Ajajaj\Ordering;

/**
 * One decorator's declared position, read off its service tag.
 *
 * The name is deliberately not the service id. A decorator's id is a deployment detail a
 * shop may re-point — the whole reason CLAUDE.md gives dotted ids at all is that they are
 * referred to from outside PHP — while the name is what another decorator's constraint says,
 * and must survive a service being renamed or replaced. That is the same argument
 * PipelineHook::name() makes.
 */
final readonly class OrderedDecorator implements RelativelyOrdered
{
    /**
     * @param list<string> $after
     * @param list<string> $before
     */
    public function __construct(
        public string $serviceId,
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
}
