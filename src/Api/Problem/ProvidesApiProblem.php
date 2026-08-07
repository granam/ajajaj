<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

/**
 * An exception that knows how it should be published.
 *
 * Implemented by the exception rather than mapped in a central table on purpose: a table
 * far from the throw site goes stale — someone adds an exception, forgets the entry, and it
 * silently publishes as a generic error. Here the type and its errors are written where
 * the failure is detected, by whoever knows what the client needs.
 */
interface ProvidesApiProblem
{
    public function apiProblem(): ApiProblem;
}
