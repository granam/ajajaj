<?php

declare(strict_types=1);

namespace Ajajaj\Tests;

/**
 * A web test against a deployment that offers PUT; every other test runs the shipped default,
 * where it is absent.
 */
abstract class PutOfferingWebTestCase extends WorkerModeWebTestCase
{
    protected static function getKernelClass(): string
    {
        return PutOfferingKernel::class;
    }
}
