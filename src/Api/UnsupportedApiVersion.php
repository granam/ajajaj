<?php

declare(strict_types=1);

namespace Ajajaj\Api;

use Symfony\Component\HttpKernel\Exception\NotAcceptableHttpException;

/**
 * 406, not 500: the request is well-formed, we simply cannot represent the response
 * in the version it asked for. The message names the versions we do support, so a
 * client can correct itself without reading the docs.
 */
final class UnsupportedApiVersion extends NotAcceptableHttpException
{
    /**
     * @param list<ApiVersion> $supportedVersions
     */
    public function __construct(string $requestedVersion, array $supportedVersions)
    {
        parent::__construct(\sprintf(
            'Unsupported API version "%s". Supported: %s.',
            $requestedVersion,
            \implode(', ', \array_map(
                static fn (ApiVersion $version): string => $version->mediaType(),
                $supportedVersions,
            )),
        ));
    }
}
