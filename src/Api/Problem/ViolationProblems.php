<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

use Symfony\Component\Validator\ConstraintViolationListInterface;

/**
 * Turns a validator's verdict into the exception a write endpoint throws.
 *
 * The rule it exists to apply in one place is the same one criteriaFrom() applies to query
 * parameters, and it is easy to get wrong per endpoint: **a single failure stays a single
 * problem**, while several become RequestHasSeveralProblems. Wrapping one violation in an `errors`
 * array would make every client unwrap a one-element array forever, for what is by far the
 * common case.
 */
interface ViolationProblems
{
    /**
     * @return \Throwable&ProvidesApiProblem the problem to throw, or the envelope carrying
     *                                       several
     *
     * @throws \InvalidArgumentException when the list is empty — a caller asking for the
     *                                   problems of a valid object has a bug, and returning
     *                                   null would push the check to every call site
     */
    public function fromViolations(ConstraintViolationListInterface $violations): \Throwable&ProvidesApiProblem;
}
