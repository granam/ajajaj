<?php

declare(strict_types=1);

namespace Ajajaj\Api\Exceptions;

use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Ajajaj\Api\UnsupportedFormatExceptionListener;
use Symfony\Component\HttpKernel\Exception\NotAcceptableHttpException;

/**
 * The client asked for a representation this API cannot produce at all — `text/csv`, not a
 * version of ours it does not have.
 *
 * A distinct type from `api-version-not-supported` because the remedies differ and a client
 * must be able to tell them apart: one is corrected by naming a version that exists, the
 * other by accepting a media type we can actually serialize. Collapsing them would tell a
 * client asking for CSV that it named a version that does not exist, which is not what
 * happened.
 */
class ApiFormatNotSupported extends NotAcceptableHttpException implements ProvidesApiProblem
{
    /**
     * @param list<string> $supportedMediaTypes empty when they could not be determined — see
     *                                          UnsupportedFormatExceptionListener, which
     *                                          recovers them from a framework message
     */
    public function __construct(
        private readonly string $requestedMediaTypes,
        private readonly array $supportedMediaTypes,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            $supportedMediaTypes === []
                ? \sprintf('Requested format "%s" is not supported.', $requestedMediaTypes)
                : \sprintf(
                    'Requested format "%s" is not supported. Supported MIME types are "%s".',
                    $requestedMediaTypes,
                    \implode('", "', $supportedMediaTypes),
                ),
            $previous,
        );
    }

    public function apiProblem(): ApiProblem
    {
        return new ApiProblem(
            type: 'api-format-not-supported',
            title: 'API format not supported',
            status: 406,
            metadata: ProblemMetadata::forHeader(
                'Accept',
                $this->requestedMediaTypes,
                // Omitted rather than published empty when unknown: `expected.allowed` says
                // "these would have been accepted", and an empty list says the API accepts
                // nothing, which is a different and false claim.
                $this->supportedMediaTypes === [] ? [] : ['allowed' => $this->supportedMediaTypes],
            ),
        );
    }
}
