<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\Exception;

use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * A query parameter this endpoint does not accept.
 *
 * Refused rather than ignored, for the reason UnknownCriteriaField gives about filter
 * fields: silently dropping input answers 200 with something the client did not ask for.
 * A mistyped `limitt=5` returns the default page size, and a `countmode=exact` — a casing
 * slip, and query parameter names are case-sensitive per RFC 3986 — returns a page with no
 * total at all. Both look like the API answered the question.
 *
 * The accepted set is published in `expected.allowed`, so a client correcting a typo does
 * not have to consult the documentation to find the name it meant.
 */
final class UnknownQueryParameter extends BadRequestHttpException implements ProvidesApiProblem
{
    /**
     * @param list<string> $allowed every parameter name this endpoint accepts
     */
    public function __construct(
        private readonly string $parameter,
        private readonly array $allowed,
    ) {
        parent::__construct(\sprintf(
            'Unknown query parameter "%s". Accepted: %s.',
            $parameter,
            \implode(', ', $allowed),
        ));
    }

    public function apiProblem(): ApiProblem
    {
        return new ApiProblem(
            type: 'unknown-query-parameter',
            title: 'Unknown query parameter',
            status: 400,
            metadata: ProblemMetadata::forParameter($this->parameter, expected: ['allowed' => $this->allowed]),
        );
    }
}
