<?php

declare(strict_types=1);

namespace Ajajaj\Api\RateLimit;

/**
 * Turns the limit off where `ajajaj.api.rate_limiter` points here: every request is allowed and
 * nothing is stored, so a write costs no round trip to a limiter's store.
 */
readonly class UnlimitedRateLimiter implements RateLimiter
{
    public function consume(string $subject): RateLimitDecision
    {
        // Only a refusal's limit is read today. A budget header built from allowed decisions must
        // not publish this one, which names no limit a client could reach.
        return RateLimitDecision::allowed(\PHP_INT_MAX, 1);
    }
}
