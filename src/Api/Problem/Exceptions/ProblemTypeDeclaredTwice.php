<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem\Exceptions;

/** Refused rather than settled by precedence: registration order would then choose the API. */
class ProblemTypeDeclaredTwice extends \LogicException
{
    public function __construct(string $exception, string $declaredBy, string $alreadyDeclaredBy)
    {
        parent::__construct(\sprintf(
            'Both %s and %s declare a problem type for %s. Keep the one in the module that '
            . 'documents it.',
            $alreadyDeclaredBy,
            $declaredBy,
            $exception,
        ));
    }
}
