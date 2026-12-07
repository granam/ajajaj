<?php

declare(strict_types=1);

namespace Ajajaj\Api\RateLimit;

/**
 * Declared on the operation, as {@see \Ajajaj\Api\Idempotency\AcceptsIdempotencyKey} is.
 */
class RateLimited
{
    public const string KEY = '_ajajaj_rate_limited';
}
