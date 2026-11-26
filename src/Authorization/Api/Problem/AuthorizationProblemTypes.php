<?php

declare(strict_types=1);

namespace Ajajaj\Authorization\Api\Problem;

use Ajajaj\Api\Problem\DeclaresProblemTypes;
use Ajajaj\Api\Problem\ProblemType;
use Ajajaj\Authorization\Exceptions\PermissionDenied;

/** The one place authorization's problem types are named. Editing a name changes the public API. */
readonly class AuthorizationProblemTypes implements DeclaresProblemTypes
{
    public function problemTypes(): array
    {
        return [
            PermissionDenied::class => new ProblemType('permission-denied', 'Permission denied'),
        ];
    }
}
