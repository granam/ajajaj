<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api\RateLimit;

use Ajajaj\Api\RateLimit\RateLimiter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * What every limiter must do, run against each implementation's real store: the property worth
 * testing is that the counting is shared, which an in-memory double would fake.
 */
abstract class RateLimiterContractTestCase extends KernelTestCase
{
    protected MockClock $clock;

    /** @var list<string> */
    protected array $subjects = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->clock = new MockClock('2026-01-15 10:00:00.000');
    }

    #[Test]
    public function the_whole_budget_may_be_spent_at_once_and_no_more(): void
    {
        $limiter = $this->limiter(requests: 3, intervalSeconds: 60);
        $subject = $this->subject();

        foreach ([1, 2, 3] as $attempt) {
            self::assertTrue($limiter->consume($subject)->allowed, "Request {$attempt} is within the burst.");
        }

        $refused = $limiter->consume($subject);

        self::assertFalse($refused->allowed);
        // One request's worth of the interval: 60 / 3.
        self::assertSame(20, $refused->retryAfterSeconds);
        self::assertSame(3, $refused->requests);
        self::assertSame(60, $refused->intervalSeconds);
    }

    /**
     * Limits that do not divide the interval evenly: rounding the time between requests must
     * never cost a client one request of its burst.
     */
    #[Test]
    #[TestWith([7])]
    #[TestWith([9])]
    #[TestWith([17])]
    #[TestWith([33])]
    #[TestWith([59])]
    #[TestWith([67])]
    public function an_uneven_budget_is_spent_whole_and_no_more(int $requests): void
    {
        $limiter = $this->limiter(requests: $requests, intervalSeconds: 60);
        $subject = $this->subject();

        for ($attempt = 1; $attempt <= $requests; ++$attempt) {
            self::assertTrue($limiter->consume($subject)->allowed, "Request {$attempt} is within the burst.");
        }

        self::assertFalse($limiter->consume($subject)->allowed);
    }

    #[Test]
    public function waiting_the_announced_time_earns_exactly_one_request(): void
    {
        $limiter = $this->limiter(requests: 3, intervalSeconds: 60);
        $subject = $this->subject();

        foreach ([1, 2, 3] as $ignored) {
            $limiter->consume($subject);
        }

        // A refused request costs nothing, so asking again does not push the wait further out.
        $retryAfter = $limiter->consume($subject)->retryAfterSeconds;
        self::assertSame($retryAfter, $limiter->consume($subject)->retryAfterSeconds);

        $this->clock->sleep($retryAfter - 1);
        self::assertFalse($limiter->consume($subject)->allowed, 'A second early is still refused.');

        $this->clock->sleep(1);
        self::assertTrue($limiter->consume($subject)->allowed);
        self::assertFalse($limiter->consume($subject)->allowed);
    }

    #[Test]
    public function a_whole_interval_restores_the_whole_budget(): void
    {
        $limiter = $this->limiter(requests: 3, intervalSeconds: 60);
        $subject = $this->subject();

        foreach ([1, 2, 3] as $ignored) {
            $limiter->consume($subject);
        }

        $this->clock->sleep(60);

        foreach ([1, 2, 3] as $attempt) {
            self::assertTrue($limiter->consume($subject)->allowed, "Request {$attempt} after the interval.");
        }
        self::assertFalse($limiter->consume($subject)->allowed);
    }

    #[Test]
    public function the_injected_clock_decides_not_the_wall_clock(): void
    {
        $limiter = $this->limiter(requests: 1, intervalSeconds: 1);
        $subject = $this->subject();

        self::assertTrue($limiter->consume($subject)->allowed);

        // Real time passes past the interval, the application clock does not move.
        \usleep(1_100_000);

        self::assertFalse($limiter->consume($subject)->allowed);
    }

    #[Test]
    public function subjects_are_counted_apart(): void
    {
        $limiter = $this->limiter(requests: 1, intervalSeconds: 60);
        $first = $this->subject();
        $second = $this->subject();

        self::assertTrue($limiter->consume($first)->allowed);
        self::assertFalse($limiter->consume($first)->allowed);
        self::assertTrue($limiter->consume($second)->allowed);
    }

    #[Test]
    public function two_limiters_on_one_store_share_the_count(): void
    {
        $subject = $this->subject();
        $oneContainer = $this->limiter(requests: 2, intervalSeconds: 60);
        $anotherContainer = $this->limiter(requests: 2, intervalSeconds: 60);

        self::assertTrue($oneContainer->consume($subject)->allowed);
        self::assertTrue($anotherContainer->consume($subject)->allowed);
        self::assertFalse($oneContainer->consume($subject)->allowed);
    }

    #[Test]
    public function more_than_one_request_per_millisecond_fails_loudly_instead_of_limiting_loosely(): void
    {
        $this->expectException(\LogicException::class);
        $this->limiter(requests: 61_000, intervalSeconds: 60)->consume($this->subject());
    }

    #[Test]
    public function a_limit_below_one_fails_loudly_instead_of_limiting_nothing(): void
    {
        $this->expectException(\LogicException::class);
        $this->limiter(requests: 0, intervalSeconds: 60)->consume($this->subject());
    }

    #[Test]
    public function the_longest_interval_allowed_still_counts_exactly(): void
    {
        $limiter = $this->limiter(requests: 1, intervalSeconds: 1_000_000_000);
        $subject = $this->subject();

        self::assertTrue($limiter->consume($subject)->allowed);
        self::assertSame(1_000_000_000, $limiter->consume($subject)->retryAfterSeconds);
    }

    #[Test]
    public function an_interval_too_long_to_count_exactly_fails_loudly(): void
    {
        $this->expectException(\LogicException::class);
        $this->limiter(requests: 1, intervalSeconds: 1_000_000_001)->consume($this->subject());
    }

    /**
     * A new limiter over the same store each call, as another container would have.
     */
    abstract protected function limiter(int $requests, int $intervalSeconds): RateLimiter;

    protected function subject(): string
    {
        $subject = 'test-' . \bin2hex(\random_bytes(8));
        $this->subjects[] = $subject;

        return $subject;
    }
}
