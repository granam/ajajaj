<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\QueryParameter\Exceptions;

use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Ajajaj\Catalogue\Api\Exceptions\QueryParameterInvalid;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * A parameter this endpoint accepts, sent in the other shape — a list where one value
 * belongs, or one value where a list does.
 *
 * `[]` is this API's one multi-value spelling, and it is a suffix on the *name*: a parameter
 * is either `availability[]`, taking several values, or `currency`, taking one. Both
 * directions are refused, because a spelling that is merely preferred is not a convention —
 * accepting `?availability=in_stock` beside `?availability[]=in_stock` would publish one
 * name describing two shapes, and leave a client guessing which the endpoint meant.
 *
 * A type of its own rather than a `query-parameter-invalid`, because the remedy differs:
 * the value is not wrong, its shape is, and a client fixing this changes how it encodes the
 * request rather than what it asks for. It is also the one parameter problem with no
 * `given.value` — an array has no scalar form — and `QueryParameterInvalid` publishes that
 * member on every instance, deliberately, so that it means one thing everywhere.
 */
class QueryParameterHasWrongShape extends BadRequestHttpException implements ProvidesApiProblem
{
    /**
     * @param string       $given    the name as sent, with `[]` when a list arrived — so a
     *                               client sees back the spelling it used rather than the one
     *                               it should have used
     * @param string       $expected the same parameter's accepted spelling, which is the whole
     *                               remedy: `availability[]` for a list, `currency` for one
     *                               value
     * @param list<string> $allowed  every parameter name this endpoint accepts, in their
     *                               accepted spellings
     */
    public function __construct(
        private readonly string $given,
        private readonly string $expected,
        private readonly array $allowed,
    ) {
        parent::__construct(\sprintf(
            'Query parameter "%s" has the wrong shape; this endpoint accepts "%s". %s',
            $given,
            $expected,
            \str_ends_with($expected, '[]')
                ? 'Repeat the parameter once per value.'
                : 'Send a single value.',
        ));
    }

    public function apiProblem(): ApiProblem
    {
        return new ApiProblem(
            type: 'query-parameter-has-wrong-shape',
            title: 'Query parameter has wrong shape',
            status: 400,
            // No `given.value`: half the cases carry an array, and there is no scalar that
            // faithfully stands for one. Omitted in both directions rather than published for
            // the scalar case alone, so the member's absence is a property of the type rather
            // than of which way the mistake went.
            metadata: ProblemMetadata::forParameter(
                $this->given,
                expected: ['parameter' => $this->expected, 'allowed' => $this->allowed],
            ),
        );
    }
}
