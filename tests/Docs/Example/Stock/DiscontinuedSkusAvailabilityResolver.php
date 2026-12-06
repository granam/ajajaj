<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Docs\Example\Stock;

use Ajajaj\Catalogue\Entity\ProductVariant;
use Ajajaj\Stock\Availability\Availability;
use Ajajaj\Stock\Availability\AvailabilityResolver;

readonly class DiscontinuedSkusAvailabilityResolver implements AvailabilityResolver
{
    /**
     * @param list<string> $discontinuedSkus
     */
    public function __construct(
        private AvailabilityResolver $inner,
        private array $discontinuedSkus,
    ) {}

    public function resolve(ProductVariant $variant): Availability
    {
        return $this->isDiscontinued($variant)
            ? Availability::OutOfStock
            : $this->inner->resolve($variant);
    }

    public function resolveMany(iterable $variants): iterable
    {
        $forInner = [];

        foreach ($variants as $variant) {
            if ($this->isDiscontinued($variant)) {
                yield (string) $variant->getId() => Availability::OutOfStock;
            } else {
                $forInner[] = $variant;
            }
        }

        yield from $this->inner->resolveMany($forInner);
    }

    private function isDiscontinued(ProductVariant $variant): bool
    {
        return \in_array($variant->getSku(), $this->discontinuedSkus, true);
    }
}
