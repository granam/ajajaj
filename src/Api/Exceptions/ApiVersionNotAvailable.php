<?php

declare(strict_types=1);

namespace Ajajaj\Api\Exceptions;

use Ajajaj\Api\ApiVersion;
use Ajajaj\Api\Problem\ApiProblem;
use Ajajaj\Api\Problem\ProblemMetadata;
use Ajajaj\Api\Problem\ProvidesApiProblem;
use Symfony\Component\HttpKernel\Exception\NotAcceptableHttpException;

/**
 * A version this API has, which the code behind this endpoint cannot produce.
 *
 * Its own type, apart from ApiVersionNotSupported, because the remedy differs: that version
 * exists, so a client may still use it elsewhere, while here it has to move to one listed.
 */
class ApiVersionNotAvailable extends NotAcceptableHttpException implements ProvidesApiProblem
{
    /** @var list<string> */
    private readonly array $producibleMediaTypes;

    /**
     * @param list<ApiVersion> $producibleVersions
     */
    public function __construct(
        private readonly ApiVersion $requestedVersion,
        array $producibleVersions,
    ) {
        $this->producibleMediaTypes = \array_map(
            static fn(ApiVersion $version): string => $version->mediaType(),
            $producibleVersions,
        );

        parent::__construct(\sprintf(
            'API version "%s" is not available on this endpoint. Available here: %s.',
            $requestedVersion->value,
            \implode(', ', $this->producibleMediaTypes),
        ));
    }

    public function apiProblem(): ApiProblem
    {
        return new ApiProblem(
            status: 406,
            metadata: ProblemMetadata::forHeader(
                'Accept',
                $this->requestedVersion->value,
                ['allowed' => $this->producibleMediaTypes],
            ),
        );
    }
}
