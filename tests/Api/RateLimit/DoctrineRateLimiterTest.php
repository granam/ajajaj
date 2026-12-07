<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api\RateLimit;

use Ajajaj\Api\RateLimit\DoctrineRateLimiter;
use Ajajaj\Api\RateLimit\Exceptions\RateLimiterUnavailable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use PHPUnit\Framework\Attributes\Test;
use Psr\Clock\ClockInterface;

/**
 * The default limiter, against the real database. The contract tests run on the test's own
 * connection, which DAMA rolls back; the concurrency tests need connections that really commit.
 */
class DoctrineRateLimiterTest extends RateLimiterContractTestCase
{
    /** @var list<Connection> */
    private array $independentConnections = [];

    /** @var list<string> */
    private array $committedSubjects = [];

    protected function tearDown(): void
    {
        $cleanupFailure = null;

        try {
            // Closed first, so no lock a test left held can block the cleanup.
            foreach ($this->independentConnections as $connection) {
                $connection->close();
            }

            if ($this->committedSubjects !== []) {
                $this->independentConnection()->executeStatement(
                    <<<'SQL'
                        DELETE FROM rate_limit
                        WHERE subject IN (?)
                        SQL,
                    [$this->committedSubjects],
                    [ArrayParameterType::STRING],
                );
            }
        } catch (\Throwable $failure) {
            $cleanupFailure = $failure;
        }

        foreach ($this->independentConnections as $connection) {
            $connection->close();
        }

        parent::tearDown();

        if ($cleanupFailure !== null) {
            throw $cleanupFailure;
        }
    }

    #[Test]
    public function a_refused_request_leaves_the_stored_time_alone(): void
    {
        $limiter = $this->limiter(requests: 1, intervalSeconds: 60);
        $subject = $this->subject();
        $limiter->consume($subject);
        $stored = $this->storedArrival($this->connection(), $subject);

        self::assertFalse($limiter->consume($subject)->allowed);
        self::assertSame($stored, $this->storedArrival($this->connection(), $subject));
    }

    /**
     * Without the row lock, two containers could both read the old time and both be allowed.
     * The budget is spent, so only the read itself can wait: a refusal writes nothing.
     */
    #[Test]
    public function a_request_waits_for_the_row_another_one_holds(): void
    {
        $subject = $this->committedSubject();
        (new DoctrineRateLimiter($this->independentConnection(), $this->clock, 1, 60))->consume($subject);

        $holder = $this->independentConnection();
        $waiter = $this->independentConnection(lockTimeoutSeconds: 1);
        $holder->beginTransaction();

        try {
            $holder->fetchOne(
                <<<'SQL'
                    SELECT theoretical_arrival
                    FROM rate_limit
                    WHERE subject = ?
                    FOR UPDATE
                    SQL,
                [$subject],
            );

            $this->expectException(RateLimiterUnavailable::class);
            (new DoctrineRateLimiter($waiter, $this->clock, 1, 60))->consume($subject);
        } finally {
            $holder->rollBack();
        }
    }

    /**
     * Two first requests both find no row; the one whose insert loses is counted after the
     * winner. On PostgreSQL the loser runs inside an outer transaction, as under DAMA, which must
     * survive the duplicate; on MySQL that outer transaction would keep the gap lock the winner
     * waits on, which is why the limiter is meant to run outside one.
     */
    #[Test]
    public function the_loser_of_two_first_requests_is_counted_after_the_winner(): void
    {
        $subject = $this->committedSubject();
        $winner = new DoctrineRateLimiter($this->independentConnection(), $this->clock, 1, 60);
        $outer = $this->independentConnection();
        $nested = $outer->getDatabasePlatform() instanceof PostgreSQLPlatform;

        if ($nested) {
            $outer->beginTransaction();
        }

        $loser = new readonly class ($outer, $this->clock, $winner) extends DoctrineRateLimiter {
            public function __construct(Connection $connection, ClockInterface $clock, private DoctrineRateLimiter $winner)
            {
                parent::__construct($connection, $clock, 1, 60);
            }

            protected function insertFirst(string $subject, int $nextArrival): void
            {
                $this->winner->consume($subject);
                parent::insertFirst($subject, $nextArrival);
            }
        };

        try {
            self::assertFalse($loser->consume($subject)->allowed);
            if ($nested) {
                self::assertEquals(1, $outer->fetchOne(
                    <<<'SQL'
                        SELECT 1
                        SQL,
                ), 'The outer transaction still runs.');
            }
        } finally {
            if ($nested) {
                $outer->rollBack();
            }
        }
    }

    protected function limiter(int $requests, int $intervalSeconds): DoctrineRateLimiter
    {
        return new DoctrineRateLimiter($this->connection(), $this->clock, $requests, $intervalSeconds);
    }

    private function storedArrival(Connection $connection, string $subject): mixed
    {
        return $connection->fetchOne(
            <<<'SQL'
                SELECT theoretical_arrival
                FROM rate_limit
                WHERE subject = ?
                SQL,
            [$subject],
        );
    }

    private function committedSubject(): string
    {
        $subject = $this->subject();
        $this->committedSubjects[] = $subject;

        return $subject;
    }

    /**
     * Built without the bundle's configuration, so outside DAMA; getParams() is @internal to DBAL,
     * so a DBAL upgrade may need this rebuilt from DATABASE_URL.
     */
    private function independentConnection(int $lockTimeoutSeconds = 5): Connection
    {
        $connection = DriverManager::getConnection($this->connection()->getParams());
        $this->independentConnections[] = $connection;

        // A test that gets its locking wrong fails in seconds instead of hanging the suite.
        $connection->executeStatement(
            $connection->getDatabasePlatform() instanceof PostgreSQLPlatform
                ? <<<'SQL'
                    SELECT set_config('lock_timeout', ?, false)
                    SQL
                : <<<'SQL'
                    SET SESSION innodb_lock_wait_timeout = ?
                    SQL,
            [$connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? $lockTimeoutSeconds . 's' : $lockTimeoutSeconds],
            [$connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? ParameterType::STRING : ParameterType::INTEGER],
        );

        return $connection;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get('doctrine.dbal.default_connection');
    }
}
