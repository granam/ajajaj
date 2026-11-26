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
 * in the version it asked for. The message names the versions we do support, so a
 * client can correct itself without reading the docs.
 */
class ApiVersionNotSupported extends NotAcceptableHttpException implements ProvidesApiProblem
{
    /** @var list<string> */
    private readonly array $supportedMediaTypes;

    /**
     * @param list<ApiVersion> $supportedVersions
     */
    public function __construct(
        private readonly string $requestedVersion,
        array $supportedVersions,
    ) {
        $this->supportedMediaTypes = \array_map(
            static fn(ApiVersion $version): string => $version->mediaType(),
            $supportedVersions,
        );

        parent::__construct(\sprintf(
            'Unsupported API version "%s". Supported: %s.',
            $requestedVersion,
            \implode(', ', $this->supportedMediaTypes),
        ));
    }

    public function apiProblem(): ApiProblem
    {
        return new ApiProblem(
            type: 'api-version-not-supported',
            title: 'API version not supported',
            status: 406,
            // The version travels in Accept, so `given` names a header rather than a
            // parameter — the reason that key varies by kind instead of being flattened.
            metadata: ProblemMetadata::forHeader(
                'Accept',
                $this->requestedVersion,
                ['allowed' => $this->supportedMediaTypes],
            ),
        );
    }
}
