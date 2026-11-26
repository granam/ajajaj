<?php

declare(strict_types=1);

namespace Ajajaj\Api\Idempotency\Exceptions;

use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A key that already answered one request arrived on a different one.
 *
 * A genuine client bug — a key generated once and reused, or reused across two unrelated
 * creates — and the one case where refusing is better than either alternative. Replaying the
 * first response would answer a question this request did not ask, and it would look like
 * success: the client would read a 201 naming a product it never sent and record it as the
 * one it did. Creating regardless would make the key mean nothing, which is the behaviour
 * the client was trying to avoid by sending it.
 *
 * `409 Conflict` rather than `423 Locked`, and the distinction is the client's next move:
 * this request will never succeed while it carries this key, so retrying it unchanged is
 * pointless — unlike the in-flight case, where retrying is precisely right.
 *
 * **The offending body is not published.** `given` names the header and its value, and stops
 * there. What the first request contained is by definition not what this client sent, and
 * echoing it back would hand whoever reused a key a copy of somebody else's request.
 */
class IdempotencyKeyReused extends ConflictHttpException implements ProvidesApiProblem
{
    public function __construct(
        private readonly string $header,
        private readonly string $key,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            \sprintf(
                'Idempotency key "%s" was already used for a different request. Use a fresh key '
                . 'for each distinct request.',
                $key,
            ),
            $previous,
        );
    }

    public function apiProblem(): ApiProblem
    {
        return new ApiProblem(
            type: 'idempotency-key-reused',
            title: 'Idempotency key reused',
            status: $this->getStatusCode(),
            // No `expected`, matching RequestAlreadyInFlight: that half holds machine-readable
            // rules — `allowed`, `minimum`, `maximum` — and what this key had to satisfy
            // cannot be written as one. "A key you have not used before" is prose, which is
            // what `detail` is for, and putting it here would hand a client reading
            // `metadata.expected` generically a sentence where every other type gives it data.
            metadata: ProblemMetadata::forHeader($this->header, $this->key),
        );
    }
}
