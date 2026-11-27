<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api\Problem\Fixture;

use Ajajaj\Api\Problem\DocumentsProblemType;

class ExampleProblemDocumentation implements DocumentsProblemType
{
    /** @param class-string<ExampleProblem> $documented */
    public function __construct(private readonly string $documented = ExampleProblem::class) {}

    public function documentedException(): string
    {
        return $this->documented;
    }

    public function metadataProperties(): array
    {
        return [];
    }

    public function description(): string
    {
        return 'The example.';
    }
}
