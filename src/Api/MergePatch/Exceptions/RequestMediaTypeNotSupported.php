<?php

declare(strict_types=1);

namespace Ajajaj\Api\MergePatch\Exceptions;

use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;

/**
 * The body arrived under a media type this operation does not accept.
 *
 * Raised by the reader rather than by API Platform, and that is a consequence of a decision
 * rather than a duplication: `deserialize: false` is what keeps a typed DTO from collapsing
 * `absent` and `null`, and it also skips DeserializeListener — which is where API Platform's
 * own 415 lives. So the check moves to where the body is now read.
 *
 * It matters most for PATCH, where the media type *is* the contract: sending a merge patch as
 * `application/json` would let a client believe full-replacement semantics applied, and an
 * omitted member would then be expected to clear rather than preserve. Refusing the type is
 * what stops that being a silent data loss.
 */
class RequestMediaTypeNotSupported extends UnsupportedMediaTypeHttpException implements ProvidesApiProblem
{
    /**
     * @param list<string> $supported
     */
    public function __construct(
        private readonly string $given,
        private readonly array $supported,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            \sprintf(
                'The request body must be sent as %s, got "%s".',
                \implode(' or ', $supported),
                $given,
            ),
            $previous,
        );
    }

    public function apiProblem(): ApiProblem
    {
        return new ApiProblem(
            type: 'request-media-type-not-supported',
            title: 'Request media type not supported',
            status: $this->getStatusCode(),
            // A header problem, so `given.header` — the same vocabulary an Accept failure
            // uses. The media type travelled in Content-Type, not in a parameter or a body
            // member, and saying so is what lets a client find it without guessing.
            metadata: ProblemMetadata::forHeader(
                'Content-Type',
                $this->given,
                ['allowed' => $this->supported],
            ),
        );
    }
}
