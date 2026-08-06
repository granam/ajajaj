<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Exception;

/**
 * A product always has at least one variant — the constructor creates one. Reaching this
 * means the invariant was broken elsewhere: a variant removed directly through the
 * collection, or an entity hydrated from a row written before the rule existed.
 */
final class ProductWithoutVariant extends \LogicException
{
    public function __construct(string $productCode)
    {
        parent::__construct(\sprintf('Product "%s" has no variant, which should be impossible.', $productCode));
    }
}
