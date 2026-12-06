<?php

declare(strict_types=1);

namespace Ajajaj\Api\VersionSupport;

use Ajajaj\Api\ApiVersion;

/**
 * Which API versions each operation can produce.
 *
 * Every list it answers contains `ApiVersion::default()`: that is what a client naming no version
 * gets, so an operation unable to produce it could answer nobody who did not ask.
 */
interface ApiVersionSupport
{
    /**
     * The versions this operation can produce, in `ApiVersion::cases()` order. An operation nobody
     * declared produces every version core knows.
     *
     * @return list<ApiVersion>
     */
    public function versionsFor(string $operation): array;

    /**
     * The versions every operation can produce: the ones a client can pin to everywhere.
     *
     * @return list<ApiVersion>
     */
    public function commonVersions(): array;
}
