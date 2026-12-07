<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api\RateLimit;

use Ajajaj\Tests\PutOfferingKernel;

/**
 * The same guard with PUT offered: on the default kernel PUT is removed before the test can
 * see it, so an opt-in write shipping without its limit would pass there.
 */
class EveryWriteIsRateLimitedWithPutOfferedTest extends EveryWriteIsRateLimitedTest
{
    protected static function getKernelClass(): string
    {
        return PutOfferingKernel::class;
    }
}
