<?php

declare(strict_types=1);

namespace Ajajaj\Api\RateLimit;

/**
 * The configured limit and the GCRA arithmetic every limiter shares, in whole microseconds.
 * Built when a limiter is asked, not when it is built: the listener is built for every request,
 * reads included, and only a limited request should fail over a bad setting.
 */
readonly class RateLimitPolicy
{
    /**
     * With room to spare: the largest number Valkey's script reaches, now plus two periods in
     * microseconds, stays below 2^53, where Lua's doubles stop counting exactly, until about 2190.
     */
    private const int MAXIMUM_INTERVAL_SECONDS = 1_000_000_000;

    public function __construct(
        public int $requests,
        public int $intervalSeconds,
    ) {
        // The emission is rounded down to a whole microsecond, which past 1 ms apart would let
        // noticeably more through than configured.
        if ($requests < 1
            || $intervalSeconds < 1
            || $intervalSeconds > self::MAXIMUM_INTERVAL_SECONDS
            || $intervalSeconds * 1000 < $requests
        ) {
            throw new \LogicException(\sprintf(
                'The rate limit must allow at least 1 request per 1 to %d seconds, and at most 1 '
                . 'request per millisecond; it is configured as %d per %d seconds.',
                self::MAXIMUM_INTERVAL_SECONDS,
                $requests,
                $intervalSeconds,
            ));
        }
    }

    public function periodMicroseconds(): int
    {
        return $this->intervalSeconds * 1_000_000;
    }

    /**
     * Rounded down, so any error favours the client.
     */
    public function emissionMicroseconds(): int
    {
        return \intdiv($this->periodMicroseconds(), $this->requests);
    }

    public function allowed(): RateLimitDecision
    {
        return RateLimitDecision::allowed($this->requests, $this->intervalSeconds);
    }

    public function refusedFor(int $waitMicroseconds): RateLimitDecision
    {
        return RateLimitDecision::refused(
            \max(1, (int) \ceil($waitMicroseconds / 1_000_000)),
            $this->requests,
            $this->intervalSeconds,
        );
    }
}
