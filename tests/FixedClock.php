<?php

declare(strict_types=1);

namespace Ajajaj\Tests;

use Psr\Clock\ClockInterface;

/**
 * A clock a test controls, and the instant most tests should build entities with.
 *
 * Entities take their creation time as an argument rather than reading a wall clock, so a
 * test has to supply one. Supplying a *fixed* one is the point: `createdAt` is a published
 * sort field, and ordering by it cannot be asserted when every row is stamped with whenever
 * the suite happened to run.
 *
 * Symfony's MockClock is the richer tool and is the right choice when a test needs to move
 * time. This exists for the far commoner case of a test that needs an instant and does not
 * care which — one obvious constant, so a fixture's timestamps are readable in a failure
 * message rather than being today's date.
 */
final readonly class FixedClock implements ClockInterface
{
    public const string INSTANT = '2026-01-15 10:00:00';

    private \DateTimeImmutable $now;

    public function __construct(string $now = self::INSTANT)
    {
        $this->now = new \DateTimeImmutable($now, new \DateTimeZone('UTC'));
    }

    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }

    /**
     * The shared instant, for a test that needs to construct an entity and nothing more.
     */
    public static function instant(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::INSTANT, new \DateTimeZone('UTC'));
    }
}
