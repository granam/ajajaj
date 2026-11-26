<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem\Exceptions;

class DeclaredClassIsNotProblem extends \LogicException
{
    public function __construct(string $class, string $declaredBy)
    {
        parent::__construct(\sprintf(
            '%s declares a problem type for "%s", which does not exist or does not implement '
            . 'ProvidesApiProblem.',
            $declaredBy,
            $class,
        ));
    }
}
