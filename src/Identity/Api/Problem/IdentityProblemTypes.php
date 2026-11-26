<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Api\Problem;

use Ajajaj\Api\Problem\DeclaresProblemTypes;
use Ajajaj\Api\Problem\ProblemType;
use Ajajaj\Exceptions\AuthenticationRequired;

/** The one place identity's problem types are named. Editing a name changes the public API. */
readonly class IdentityProblemTypes implements DeclaresProblemTypes
{
    public function problemTypes(): array
    {
        return [
            AuthenticationRequired::class => new ProblemType('authentication-required', 'Authentication required'),
        ];
    }
}
