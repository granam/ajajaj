<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\Exception;

use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * A parameter this endpoint accepts, sent in array syntax — `?availability[]=in_stock`.
 *
 * `[]` is what PHP, Rails and most HTTP client libraries emit for a list, so it is the
 * natural first guess for a parameter that genuinely takes several values. This API spells
 * that comma-separated, and without this the client was told only that its value was
 * non-scalar: `ParameterBag::getString()` throws before an endpoint's own validation runs,
 * so the answer carried no `expected` and named no remedy.
 *
 * A type of its own rather than an `invalid-query-parameter`, because the remedy differs:
 * the value is not wrong, its spelling is, and a client fixing this changes how it encodes
 * the request rather than what it asks for. It is also the one parameter problem with no
 * `given.value` — an array has no scalar form — and `InvalidQueryParameter` publishes that
 * member on every instance, deliberately, so that it means one thing everywhere.
 */
final class NonScalarQueryParameter extends BadRequestHttpException implements ProvidesApiProblem
{
    /**
     * @param list<string> $allowed every parameter name this endpoint accepts. The remedy is
     *                              the accepted set, as it is for every other malformed value
     *                              here — the name is right, so what a client needs is the
     *                              confirmation that it is, plus the convention below
     */
    public function __construct(
        private readonly string $parameter,
        private readonly array $allowed,
    ) {
        parent::__construct(\sprintf(
            'Query parameter "%s" was sent as an array. Send a single value; '
            . 'separate several with commas.',
            $parameter,
        ));
    }

    public function apiProblem(): ApiProblem
    {
        return new ApiProblem(
            type: 'non-scalar-query-parameter',
            title: 'Non-scalar query parameter',
            status: 400,
            // No `given.value`: the client sent an array and there is no scalar that
            // faithfully stands for one. Publishing the comma-joined form would show it a
            // value it never sent, and `given.parameter` already identifies the input.
            metadata: ProblemMetadata::forParameter($this->parameter, expected: ['allowed' => $this->allowed]),
        );
    }
}
