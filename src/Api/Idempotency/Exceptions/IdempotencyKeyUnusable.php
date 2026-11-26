<?php

declare(strict_types=1);

namespace Ajajaj\Api\Idempotency\Exceptions;

use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * The key is too long, or carries characters a key cannot carry.
 *
 * Refused rather than truncated or hashed into shape, because both of those silently merge
 * two keys the client meant to keep apart — and a client whose keys have collided is told
 * its second request was a duplicate of its first, which is the exact wrong answer.
 *
 * `400` rather than `422`: the header is malformed, so this is not a field of the body
 * breaking a rule and there is no JSON Pointer to address it by.
 */
class IdempotencyKeyUnusable extends BadRequestHttpException implements ProvidesApiProblem
{
    public function __construct(
        private readonly string $header,
        private readonly string $key,
        private readonly int $maxLength,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            \sprintf(
                'An idempotency key must be at most %d printable ASCII characters.',
                $maxLength,
            ),
            $previous,
        );
    }

    public function apiProblem(): ApiProblem
    {
        return new ApiProblem(
            type: 'idempotency-key-unusable',
            title: 'Idempotency key unusable',
            status: $this->getStatusCode(),
            metadata: ProblemMetadata::forHeader(
                $this->header,
                // Truncated before it is published, because the value being unpublishably long
                // is one of the two reasons this is raised — echoing it whole would put the
                // problem into the body describing it. Control characters go the same way,
                // since a problem body is read by people as well as clients.
                $this->publishable(),
                ['maxLength' => $this->maxLength],
            ),
        );
    }

    private function publishable(): string
    {
        $printable = \preg_replace('/[^\x21-\x7e]/', '?', $this->key) ?? '';

        return \strlen($printable) > $this->maxLength
            ? \substr($printable, 0, $this->maxLength) . '…'
            : $printable;
    }
}
