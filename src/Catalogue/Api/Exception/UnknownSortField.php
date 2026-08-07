<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\Exception;

use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * The client asked to sort by something the source does not offer.
 *
 * Publishes the allowed values as an extension member, so a client can correct itself — or
 * a developer can see the answer — without reading the prose.
 */
final class UnknownSortField extends BadRequestHttpException implements ProvidesApiProblem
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
            \sprintf('Cannot sort products by "%s". Available: %s.', $field, \implode(', ', $allowed)),
            $previous,
        );
    }

    public function apiProblem(): ApiProblem
    {
        return new ApiProblem(
            type: 'unknown-sort-field',
            title: 'Unknown sort field',
            status: 400,
            metadata: new ProblemMetadata(
                parameter: 'sort',
                value: $this->field,
                extra: ['allowed' => $this->allowed],
            ),
        );
    }
}
