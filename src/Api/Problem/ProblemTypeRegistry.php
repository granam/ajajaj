<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

interface ProblemTypeRegistry
{
    /**
     * A subclass that no module declares publishes the type of its nearest declared parent.
     *
     * @param class-string<ProvidesApiProblem> $exception
     *
     * @throws Exceptions\ProblemTypeNotDeclared
     */
    public function typeOf(string $exception): ProblemType;

    /** @return array<class-string<ProvidesApiProblem>, ProblemType> */
    public function all(): array;
}
