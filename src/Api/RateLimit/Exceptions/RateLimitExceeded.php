<?php

declare(strict_types=1);

namespace Ajajaj\Api\RateLimit\Exceptions;

use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

class RateLimitExceeded extends TooManyRequestsHttpException implements ProvidesApiProblem
{
    public function __construct(
        int $retryAfterSeconds,
        private readonly int $requests,
        private readonly int $intervalSeconds,
    ) {
        parent::__construct(
            $retryAfterSeconds,
            \sprintf(
                'This account may make %d limited requests per %d seconds. Retry after %d seconds.',
                $requests,
                $intervalSeconds,
                $retryAfterSeconds,
            ),
        );
    }

    public function apiProblem(): ApiProblem
    {
        return new ApiProblem(
            status: $this->getStatusCode(),
            metadata: new ProblemMetadata(extra: [
                'limit' => ['requests' => $this->requests, 'seconds' => $this->intervalSeconds],
            ]),
        );
    }
}
