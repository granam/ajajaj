<?php

declare(strict_types=1);

namespace Ajajaj\Api;

use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Symfony\Component\HttpKernel\Exception\NotAcceptableHttpException;

/**
 * The client asked for a representation this API cannot produce at all — `text/csv`, not a
 * version of ours it does not have.
 *
 * A distinct type from `unsupported-api-version` because the remedies differ and a client
 * must be able to tell them apart: one is corrected by naming a version that exists, the
 * other by accepting a media type we can actually serialize. Collapsing them would tell a
 * client asking for CSV that it named a version that does not exist, which is not what
 * happened.
 */
final class UnsupportedApiFormat extends NotAcceptableHttpException implements ProvidesApiProblem
{
    /**
     * @param list<string> $supportedMediaTypes
     */
    public function __construct(
        private readonly string $requestedMediaTypes,
        private readonly array $supportedMediaTypes,
    ) {
        parent::__construct(\sprintf(
            'Requested format "%s" is not supported. Supported MIME types are "%s".',
            $requestedMediaTypes,
            \implode('", "', $supportedMediaTypes),
        ));
    }

    public function apiProblem(): ApiProblem
    {
        return new ApiProblem(
            type: 'unsupported-api-format',
            title: 'Unsupported API format',
            status: 406,
            metadata: ProblemMetadata::forHeader(
                'Accept',
                $this->requestedMediaTypes,
                ['supported' => $this->supportedMediaTypes],
            ),
        );
    }
}
