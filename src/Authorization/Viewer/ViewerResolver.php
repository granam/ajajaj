<?php

declare(strict_types=1);

namespace Ajajaj\Authorization\Viewer;

/**
 * Answers who is asking, for the request being handled now.
 *
 * A seam rather than a static lookup, because what a viewer *is* differs by deployment: this
 * implementation reads the security token and flattens role assignments, while a plugin
 * serving a B2B storefront might add the customer's group, and an integration might resolve a
 * machine account. Every one of them produces a {@see Viewer}; none of them may produce
 * something a caller has to interrogate differently.
 */
interface ViewerResolver
{
    public function resolve(): Viewer;
}
