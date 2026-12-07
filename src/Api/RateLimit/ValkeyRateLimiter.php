<?php

declare(strict_types=1);

namespace Ajajaj\Api\RateLimit;

use Ajajaj\Api\RateLimit\Exceptions\RateLimiterUnavailable;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Symfony\Component\Cache\Exception\InvalidArgumentException as CacheInvalidArgumentException;

/**
 * GCRA in one Lua script, so reading, deciding and writing are one atomic step for concurrent
 * requests. It stores one number per subject: the theoretical arrival time, in microseconds.
 */
readonly class ValkeyRateLimiter implements RateLimiter
{
    private const string KEY_PREFIX = 'ajajaj:rate_limit:';

    private const string CONNECTION_ID = 'ajajaj.api.rate_limit_valkey';

    /**
     * ARGV: now (the application clock's, never Valkey's TIME), emission interval and period, in
     * whole microseconds, so Lua's doubles add them exactly. Returns {1, 0} when counted, {0,
     * microseconds to wait} when refused. The expiry, on Valkey's clock, outlives the state by a
     * period, so a lagging clock loses nothing.
     */
    private const string CONSUME = <<<'LUA'
        local now = tonumber(ARGV[1])
        local emission = tonumber(ARGV[2])
        local period = tonumber(ARGV[3])
        local arrival = math.max(tonumber(redis.call('GET', KEYS[1]) or now), now)
        local nextArrival = arrival + emission
        local wait = nextArrival - period - now
        if wait > 0 then
            return {0, math.ceil(wait)}
        end
        redis.call('SET', KEYS[1], string.format('%.0f', nextArrival), 'PX', math.ceil((nextArrival - now + period) / 1000))
        return {1, 0}
        LUA;

    /**
     * @param ContainerInterface $connection a locator holding the one Redis service, so a
     *                                        request that is not limited never connects
     */
    public function __construct(
        private ContainerInterface $connection,
        private ClockInterface $clock,
        private int $requests,
        private int $intervalSeconds,
    ) {}

    public function consume(string $subject): RateLimitDecision
    {
        $policy = new RateLimitPolicy($this->requests, $this->intervalSeconds);

        /** @var \Redis $valkey */
        $valkey = $this->connection->get(self::CONNECTION_ID);

        try {
            $valkey->clearLastError();
            $result = $valkey->eval(
                self::CONSUME,
                [
                    self::KEY_PREFIX . $subject,
                    $this->clock->now()->format('Uu'),
                    (string) $policy->emissionMicroseconds(),
                    (string) $policy->periodMicroseconds(),
                ],
                1,
            );
        } catch (\RedisException $failure) {
            throw new RateLimiterUnavailable($failure->getMessage(), 0, $failure);
        } catch (CacheInvalidArgumentException $failure) {
            // The lazy service connects, and parses its URL, at its first call (clearLastError),
            // so that stays inside the try. Anything but a failed connect is a configuration
            // error, and must not switch the limit off.
            if (!self::isFailedConnect($failure->getMessage())) {
                throw $failure;
            }

            throw new RateLimiterUnavailable($failure->getMessage(), 0, $failure);
        }

        if (!\is_array($result) || !\is_int($result[0] ?? null) || !\is_int($result[1] ?? null)) {
            // phpredis answers an error reply (a Lua error, READONLY after a failover) with false
            // rather than an exception; the server's own message is the only cause there is.
            throw new RateLimiterUnavailable($valkey->getLastError() ?? 'The script returned no decision.');
        }

        return $result[0] === 1 ? $policy->allowed() : $policy->refusedFor($result[1]);
    }

    /**
     * Symfony raises a failed connect and a wrong URL as one InvalidArgumentException, so the
     * message is all that tells them apart (RedisTrait::createConnection).
     */
    private static function isFailedConnect(string $message): bool
    {
        return (\str_starts_with($message, 'Redis connection failed')
            && !\str_contains($message, 'DB index is out of range'))
            || \str_starts_with($message, 'Failed to retrieve master information from sentinel');
    }
}
