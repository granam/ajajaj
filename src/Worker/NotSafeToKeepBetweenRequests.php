<?php

declare(strict_types=1);

namespace Ajajaj\Worker;

/**
 * A class's "not for me" to a parent flagged {@see SafeToKeepBetweenRequests}: its state is
 * checked, what it inherits and can reach included. What such a parent keeps in private
 * properties stays safe, because this class has no access to it.
 *
 * A mark on one property is not affected: it goes with that property.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class NotSafeToKeepBetweenRequests
{
    public function __construct(
        public ?string $because = null,
    ) {}
}
