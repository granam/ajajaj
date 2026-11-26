<?php

declare(strict_types=1);

namespace Ajajaj\Api\Problem;

use Ajajaj\Api\Exceptions\RequestFieldInvalid;
use Ajajaj\Api\Exceptions\RequestHasSeveralProblems;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\ConstraintViolationListInterface;

/**
 * Publishes each violation as an `invalid-request-field` problem addressed by JSON Pointer.
 */
readonly class PointerViolationProblems implements ViolationProblems
{
    public function fromViolations(ConstraintViolationListInterface $violations): \Throwable&ProvidesApiProblem
    {
        $problems = \array_map(
            $this->problemFor(...),
            \iterator_to_array($violations, preserve_keys: false),
        );

        if ($problems === []) {
            throw new \InvalidArgumentException('A valid object has no problems to publish.');
        }

        // One failure stays one problem — the same rule the query-parameter path applies, and
        // for the same reason: wrapping the common case would make every client unwrap a
        // single-element array forever.
        return \count($problems) === 1 ? $problems[0] : new RequestHasSeveralProblems($problems);
    }

    private function problemFor(ConstraintViolationInterface $violation): RequestFieldInvalid
    {
        return new RequestFieldInvalid(
            pointer: ViolationPointer::fromPropertyPath($violation->getPropertyPath()),
            value: $violation->getInvalidValue(),
            // The constraint's own message, which is written in the entity next to the rule it
            // describes. Rewriting it here would put the prose a client reads a long way from
            // the constraint that decides when they read it.
            message: (string) $violation->getMessage(),
        );
    }
}
