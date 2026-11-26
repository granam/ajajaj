<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\Exceptions;

use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class FilterFieldUnknown extends BadRequestHttpException implements ProvidesApiProblem
{
    /**
     * @param list<string> $allowed
     */
    public function __construct(
        private readonly string $field,
        private readonly array $allowed,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            \sprintf('Cannot filter products by "%s". Available: %s.', $field, \implode(', ', $allowed)),
            $previous,
        );
    }

    public function apiProblem(): ApiProblem
    {
        return new ApiProblem(
            type: 'filter-field-unknown',
            title: 'Filter field unknown',
            status: 400,
            // No query parameter is called `filter`, so nothing is reported as `given`.
            metadata: new ProblemMetadata(
                expected: ['allowed' => $this->allowed],
                extra: ['filter' => ['field' => $this->field]],
            ),
        );
    }
}
