# Answer availability from somewhere else

Whether a variant can be sold is answered by one service, `ajajaj.stock.availability_resolver`,
through the `AvailabilityResolver` interface. Core's own answer comes from a flag a merchant sets
on the variant. This guide puts a rule in front of it: a list of discontinued SKUs that are out of
stock whatever their flag says.

The same shape answers from a supplier's API or a warehouse system: decorate the service, answer
what you know, and pass the rest on.

## Write the decorator

<!-- snippet: tests/Docs/Example/Stock/DiscontinuedSkusAvailabilityResolver.php -->
```php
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
```

What the interface holds you to:

- **It answers whether a variant can be sold, never how many.** `Availability` has four cases:
  `InStock`, `OnBackorder` and `PreOrder` can be sold, `OutOfStock` cannot. Ask the case with
  `isSellable()` rather than comparing it yourself, so a checkout and a storefront cannot disagree.
- **`resolveMany()` answers every variant it is given**, keyed by the variant's id. There is no
  "unknown": a resolver that cannot answer for a variant is broken. A short answer is not quietly
  tolerated either, because the projection deletes a variant's row before writing the new one, so a
  variant left out would vanish from every availability filter. The example answers the
  discontinued ones itself and hands the inner resolver only the rest, in one batch.

## Register it

<!-- snippet: tests/Docs/Example/Stock/services.yaml -->
```yaml
services:
    app.stock.discontinued_skus_availability_resolver:
        class: Ajajaj\Tests\Docs\Example\Stock\DiscontinuedSkusAvailabilityResolver
        decorates: ajajaj.stock.availability_resolver
        arguments:
            $inner: '@.inner'
            $discontinuedSkus: [ 'TEA-OOLONG-50', 'TEA-OOLONG-100' ]
        tags:
            - { name: ajajaj.ordering.decorator, decorator: discontinued_skus }
```

As with [the price resolver](decorate-the-price-resolver.md#register-it), the
`ajajaj.ordering.decorator` tag names the decorator so others can order themselves against it.

## Know what it does not change

The `?availability[]=` filter reads a projection of what this service answered, refreshed when a
variant is written. Variants written before the decorator was installed keep their old projected
availability until each is written again. What a product page shows is resolved fresh.
