<?php

declare(strict_types=1);

namespace Ajajaj\Controller;

use Ajajaj\Api\ApiVersion;
use Ajajaj\Api\VersionSupport\DeclaresApiVersions;
use Ajajaj\Api\VersionSupport\ProducibleVersions;

/** What the entrypoint can produce, declared through the interface a plugin would use. */
readonly class EntrypointApiVersions implements DeclaresApiVersions
{
    public function producibleVersions(): array
    {
        return [
            new ProducibleVersions(ApiEntrypointController::ROUTE, [ApiVersion::V1]),
        ];
    }
}
