<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem\Exceptions;

/** A programming error, so it fails loudly: a made-up type would reach clients as a contract. */
class ProblemTypeNotDeclared extends \LogicException
{
    public function __construct(string $exception)
    {
        parent::__construct(\sprintf(
            'No problem type is declared for %s. Add it to the DeclaresProblemTypes of its module.',
            $exception,
        ));
    }
}
