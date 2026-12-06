<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Docs\Fixture;

class Quoted
{
    // region greet
    public function greet(): string
    {
        return 'hello';
    }
    // endregion

    // region unclosed
    public function part(): void {}
}
