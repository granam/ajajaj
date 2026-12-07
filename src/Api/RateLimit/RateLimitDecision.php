<?php

declare(strict_types=1);

namespace Ajajaj\Api\RateLimit;

readonly class RateLimitDecision
{
    private function __construct(
        public bool $allowed,
        public int $retryAfterSeconds,
        public int $requests,
        public int $intervalSeconds,
    ) {}

    public static function allowed(int $requests, int $intervalSeconds): self
    {
        return new self(true, 0, $requests, $intervalSeconds);
    }

    public static function refused(int $retryAfterSeconds, int $requests, int $intervalSeconds): self
    {
        return new self(false, $retryAfterSeconds, $requests, $intervalSeconds);
    }
}
