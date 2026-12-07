<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Identity;

use Ajajaj\Tests\PutOfferingKernel;

/**
 * The same comparison with PUT offered: on the default kernel PUT is removed before the test
 * can see it, so an opt-in operation shipping without its padlock would pass there.
 */
class AccessTokenSecuritySchemeWithPutOfferedTest extends AccessTokenSecuritySchemeTest
{
    protected static function getKernelClass(): string
    {
        return PutOfferingKernel::class;
    }
}
