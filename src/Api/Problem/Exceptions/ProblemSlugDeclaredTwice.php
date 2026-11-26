<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem\Exceptions;

class ProblemSlugDeclaredTwice extends \LogicException
{
    public function __construct(string $slug, string $exception, string $alreadyUsedBy)
    {
        parent::__construct(\sprintf(
            'The problem type "%s" is declared for both %s and %s. A client branches on it, so it '
            . 'names one kind of error.',
            $slug,
            $alreadyUsedBy,
            $exception,
        ));
    }
}
