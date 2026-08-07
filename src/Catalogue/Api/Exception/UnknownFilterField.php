<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\Exception;

use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class UnknownFilterField extends BadRequestHttpException implements ProvidesApiProblem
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
            type: 'unknown-filter-field',
            title: 'Unknown filter field',
            status: 400,
            metadata: new ProblemMetadata(
                parameter: 'filter',
                value: $this->field,
                extra: ['allowed' => $this->allowed],
            ),
        );
    }
}
