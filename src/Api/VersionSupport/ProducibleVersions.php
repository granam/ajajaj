<?php

declare(strict_types=1);

namespace Ajajaj\Api\VersionSupport;

use Ajajaj\Api\ApiVersion;

/**
 * The versions one module can produce for one operation.
 *
 * `$operation` is the route name, which for an API Platform operation is its operation name: the
 * one key every route has at `kernel.request`, where the version is negotiated.
 */
readonly class ProducibleVersions
{
    /**
     * @param list<ApiVersion> $versions
     */
    public function __construct(
        public string $operation,
        public array $versions,
    ) {}
}
