<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem\Exceptions;

class ProblemTypeNotDeclared extends \LogicException
{
    public function __construct(string $exception)
    {
        parent::__construct(\sprintf(
            'The problem type of %s is documented, but no DeclaresProblemTypes names it. Add it '
            . 'to the one of its module.',
            $exception,
        ));
    }
}
