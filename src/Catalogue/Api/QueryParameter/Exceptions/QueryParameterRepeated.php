<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api\QueryParameter\Exceptions;

use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * A parameter sent more than once in the spelling this endpoint accepts, where PHP keeps only
 * the last value.
 *
 * Not a wrong shape: the spelling is right, so there is no spelling to correct it to. The client
 * sent two answers to one question and has to choose, which is a different remedy.
 */
class QueryParameterRepeated extends BadRequestHttpException implements ProvidesApiProblem
{
    public function __construct(
        private readonly string $parameter,
        int $occurrences,
    ) {
        parent::__construct(\sprintf(
            'Query parameter "%s" was sent %d times, and only one of its values could be read. Send it once.',
            $parameter,
            $occurrences,
        ));
    }

    public function apiProblem(): ApiProblem
    {
        // No `given.value`: there were several, and naming the one PHP kept would repeat its choice.
        return new ApiProblem(status: 400, metadata: ProblemMetadata::forParameter($this->parameter));
    }
}
