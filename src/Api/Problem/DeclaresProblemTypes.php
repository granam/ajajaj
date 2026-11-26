<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

/**
 * The problem types a module publishes, each against the exception that raises it. Editing a name
 * here changes the public API; renaming an exception does not, as a `::class` key moves with it.
 */
interface DeclaresProblemTypes
{
    /** @return array<class-string<ProvidesApiProblem>, ProblemType> */
    public function problemTypes(): array;
}
