<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api\Problem\Fixture;

use Ajajaj\Api\Problem\DeclaresProblemTypes;
use Ajajaj\Api\Problem\ProblemType;
use Ajajaj\Api\Problem\ProvidesApiProblem;

readonly class ExampleProblemTypes implements DeclaresProblemTypes
{
    /** @param array<class-string<ProvidesApiProblem>, ProblemType> $types */
    public function __construct(private array $types) {}

    public function problemTypes(): array
    {
        return $this->types;
    }
}
