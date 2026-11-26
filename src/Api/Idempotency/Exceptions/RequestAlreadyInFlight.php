<?php

declare(strict_types=1);

namespace Ajajaj\Api\Idempotency\Exceptions;

use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The same key arrived while its first request was still running.
 *
 * The case a naive implementation misses, because it is a race rather than a repeat: nothing
 * is stored yet, so a store that only remembered *finished* requests would let both through
 * and create twice — the precise failure the header exists to prevent.
 *
 * `423 Locked` rather than `409 Conflict`, from docs/priorities.md, which adopted it from the
 * incumbent's operational contract. The two say different things to a client: a conflict is
 * about the request, and retrying it unchanged would be pointless, while a lock is about the
 * moment, and retrying the identical request shortly is exactly the right move. Answering 409
 * here would tell a client to give up on a request that is about to succeed.
 */
class RequestAlreadyInFlight extends HttpException implements ProvidesApiProblem
{
    public function __construct(
        private readonly string $header,
        private readonly string $key,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            Response::HTTP_LOCKED,
            \sprintf(
                'A request carrying idempotency key "%s" is still being processed. Retry shortly; '
                . 'the original answer will be replayed.',
                $key,
            ),
            $previous,
        );
    }

    public function apiProblem(): ApiProblem
    {
        return new ApiProblem(
            type: 'request-already-in-flight',
            title: 'Request already in flight',
            status: $this->getStatusCode(),
            // A header problem, so `given.header` — the same vocabulary Content-Type and
            // Accept failures use. No `expected`: nothing about the value was wrong, so
            // publishing a rule it broke would describe a failure that did not happen.
            metadata: ProblemMetadata::forHeader($this->header, $this->key),
        );
    }
}
