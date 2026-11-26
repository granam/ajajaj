<?php

declare(strict_types=1);

namespace Ajajaj\Worker;

/**
 * The developer's decision that any following request, another customer's, can safely reuse
 * what is kept: in one property, or on a class in all of them, ones added later included.
 *
 * A flag on a class is not inherited in silence. Every class extending it has to say whether
 * it holds there too, with this or with {@see NotSafeToKeepBetweenRequests}.
 *
 * `StatelessResidentServicesPass` takes the mark at its word. It keeps and clears nothing.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_PROPERTY)]
class SafeToKeepBetweenRequests
{
    public function __construct(
        public ?string $because = null,
    ) {}
}
