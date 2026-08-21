<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Source;

use Ajajaj\Catalogue\Source\Range;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RangeTest extends TestCase
{
    #[Test]
    public function a_range_keeps_both_bounds(): void
    {
        $range = Range::between(100, 500);

        self::assertSame(100, $range->minimum);
        self::assertSame(500, $range->maximum);
    }

    #[Test]
    public function a_range_may_be_open_at_either_end(): void
    {
        self::assertNull(Range::atLeast(100)->maximum);
        self::assertNull(Range::atMost(500)->minimum);
    }

    /**
     * Refused rather than swapped. A client that sent them the wrong way round has a bug,
     * and quietly answering the range it did not ask for hides it — the same reasoning that
     * refuses an over-large `limit` instead of clamping it.
     */
    #[Test]
    public function a_reversed_range_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Range::between(500, 100);
    }

    /**
     * A range constraining nothing is almost always a dropped parameter or a misspelt name,
     * and answering the whole catalogue makes the mistake look like a working filter.
     */
    #[Test]
    public function a_range_with_no_bounds_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Range::between(null, null);
    }

    /**
     * A single point is a legitimate range — "exactly 500" — so equal bounds must not be
     * caught by the reversal check.
     */
    #[Test]
    public function equal_bounds_are_a_valid_range(): void
    {
        $range = Range::between(500, 500);

        self::assertSame(500, $range->minimum);
        self::assertSame(500, $range->maximum);
    }
}
