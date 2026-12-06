<?php

declare(strict_types=1);

namespace Ajajaj\Api\Exceptions;

use Ajajaj\Api\ApiVersion;
use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Symfony\Component\HttpKernel\Exception\NotAcceptableHttpException;

/**
 * 406, not 500: the request is well-formed, we simply cannot represent the response
 * in the version it asked for. The message names the versions this endpoint can produce, so
 * a client can correct itself without reading the docs.
 */
class ApiVersionNotSupported extends NotAcceptableHttpException implements ProvidesApiProblem
{
    /** @var list<string> */
    private readonly array $producibleMediaTypes;

    /**
     * @param list<ApiVersion> $producibleVersions what this endpoint can produce, not every version
     *                                             core knows: a client corrects itself towards these
     */
    public function __construct(
        private readonly string $requestedVersion,
        array $producibleVersions,
    ) {
        $this->producibleMediaTypes = \array_map(
            static fn(ApiVersion $version): string => $version->mediaType(),
            $producibleVersions,
        );

        parent::__construct(\sprintf(
            'Unsupported API version "%s". Available on this endpoint: %s.',
            $requestedVersion,
            \implode(', ', $this->producibleMediaTypes),
        ));
    }

    public function apiProblem(): ApiProblem
    {
        return new ApiProblem(
            status: 406,
            // The version travels in Accept, so `given` names a header rather than a
            // parameter — the reason that key varies by kind instead of being flattened.
            metadata: ProblemMetadata::forHeader(
                'Accept',
                $this->requestedVersion,
                ['allowed' => $this->producibleMediaTypes],
            ),
        );
    }
}
