<?php

declare(strict_types=1);

namespace Ajajaj\Api\RateLimit;

use Ajajaj\Api\RateLimit\Exceptions\RateLimiterUnavailable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Psr\Clock\ClockInterface;

/**
 * GCRA in the database every deployment has: one row per subject holding the theoretical
 * arrival time, read under a row lock so concurrent requests of one subject decide in turn.
 * Portable SQL only, so PostgreSQL and MySQL/MariaDB run the same statements. Meant to run
 * outside any transaction, as at kernel.request (docs/implementation/rate-limit.md).
 */
readonly class DoctrineRateLimiter implements RateLimiter
{
    public const string TABLE = 'rate_limit';

    private const string POSTGRESQL_LOCK_NOT_AVAILABLE = '55P03';

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        private int $requests,
        private int $intervalSeconds,
    ) {}

    public function consume(string $subject): RateLimitDecision
    {
        $policy = new RateLimitPolicy($this->requests, $this->intervalSeconds);
        $now = (int) $this->clock->now()->format('Uu');

        try {
            $decision = $this->connection->transactional(fn(): ?RateLimitDecision => $this->decideLocked($subject, $now, $policy));

            if ($decision !== null) {
                return $decision;
            }

            // Inserted after the locking transaction ends, since on MySQL two FOR UPDATEs finding
            // no row take gap locks and their inserts deadlock; in a transaction of its own, so a
            // duplicate cannot abort an outer PostgreSQL one. A first request is always allowed.
            try {
                $this->connection->transactional(fn() => $this->insertFirst($subject, $now + $policy->emissionMicroseconds()));

                return $policy->allowed();
            } catch (UniqueConstraintViolationException) {
                return $this->connection->transactional(fn(): ?RateLimitDecision => $this->decideLocked($subject, $now, $policy))
                    ?? throw new \LogicException(\sprintf(
                        'The rate-limit row of "%s" is a duplicate yet invisible: the limiter runs '
                        . 'inside a PostgreSQL REPEATABLE READ or SERIALIZABLE transaction.',
                        $subject,
                    ));
            }
        } catch (DeadlockException | LockWaitTimeoutException $failure) {
            throw new RateLimiterUnavailable($failure->getMessage(), 0, $failure);
        } catch (DriverException $failure) {
            // PostgreSQL's lock_timeout has no DBAL class of its own.
            if ($failure->getSQLState() !== self::POSTGRESQL_LOCK_NOT_AVAILABLE) {
                throw $failure;
            }

            throw new RateLimiterUnavailable($failure->getMessage(), 0, $failure);
        }
    }

    /**
     * Null when the subject has no row yet.
     */
    private function decideLocked(string $subject, int $now, RateLimitPolicy $policy): ?RateLimitDecision
    {
        $stored = $this->connection->createQueryBuilder()
            ->select('theoretical_arrival')
            ->from(self::TABLE)
            ->where('subject = :subject')
            ->setParameter('subject', $subject)
            ->forUpdate()
            ->fetchOne();
        \assert($stored === false || \is_int($stored) || \is_string($stored));

        if ($stored === false) {
            return null;
        }

        $nextArrival = \max((int) $stored, $now) + $policy->emissionMicroseconds();
        $wait = $nextArrival - $policy->periodMicroseconds() - $now;

        if ($wait > 0) {
            return $policy->refusedFor($wait);
        }

        $this->connection->update(
            self::TABLE,
            ['theoretical_arrival' => $nextArrival],
            ['subject' => $subject],
            ['theoretical_arrival' => ParameterType::INTEGER],
        );

        return $policy->allowed();
    }

    /**
     * @throws UniqueConstraintViolationException when a concurrent first request won
     */
    protected function insertFirst(string $subject, int $nextArrival): void
    {
        $this->connection->insert(
            self::TABLE,
            ['subject' => $subject, 'theoretical_arrival' => $nextArrival],
            ['theoretical_arrival' => ParameterType::INTEGER],
        );
    }
}
