<?php

declare(strict_types=1);

namespace Ajajaj\Api\Idempotency\Exceptions;

use Ajajaj\Api\Idempotency\IdempotencyListener;
use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * The store could not answer, so the request cannot be told apart from its own retry.
 *
 * Refusing is the only honest answer, and it is the opposite of what a cache would do. A
 * cache that cannot be reached is skipped, because its absence costs time and nothing else;
 * this store is the thing that stops a retry creating a second product, so proceeding
 * without it would silently drop the guarantee the client asked for — and drop it exactly
 * when the infrastructure is unhealthy and retries are most likely.
 *
 * `503` rather than `500` because the request is fine and the deployment is not, so the
 * remedy is to retry rather than to change anything — which `Retry-After` says outright.
 */
class IdempotencyStoreUnavailable extends ServiceUnavailableHttpException implements ProvidesApiProblem
{
    private const int RETRY_AFTER_SECONDS = 5;

    public function __construct(
        private readonly string $key,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            self::RETRY_AFTER_SECONDS,
            'The idempotency store could not be reached, so this request cannot be told apart '
            . 'from a retry of itself. It was not carried out.',
            $previous,
        );
    }

    public function apiProblem(): ApiProblem
    {
        return new ApiProblem(
            type: 'idempotency-store-unavailable',
            title: 'Idempotency store unavailable',
            status: $this->getStatusCode(),
            // The key is echoed as the input this request was refused *about*, so a client
            // reading logs can tell which retry never happened. Nothing was wrong with it,
            // hence no `expected`.
            metadata: ProblemMetadata::forHeader(IdempotencyListener::HEADER, $this->key),
        );
    }
}
