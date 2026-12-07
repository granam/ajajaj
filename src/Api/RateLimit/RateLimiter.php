<?php

declare(strict_types=1);

namespace Ajajaj\Api\RateLimit;

use Ajajaj\Api\RateLimit\Exceptions\RateLimiterUnavailable;

/**
 * Counts requests per subject in a store every container shares; a per-container one would
 * let n containers allow n times the rate.
 */
interface RateLimiter
{
    /**
     * Counts one request against the subject's budget, unless that budget is spent: a refused
     * request costs nothing.
     *
     * @throws RateLimiterUnavailable when the store cannot answer
     */
    public function consume(string $subject): RateLimitDecision;
}
