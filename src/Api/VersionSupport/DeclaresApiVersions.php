<?php

declare(strict_types=1);

namespace Ajajaj\Api\VersionSupport;

/**
 * Names the API versions a module's code can produce, per operation it takes part in.
 *
 * An operation serves only the versions every declaration naming it allows, so one module cannot
 * promise a version another cannot render. A declaration is a promise kept by hand: nothing yet
 * branches on the negotiated version while serializing, so nothing checks it either.
 */
interface DeclaresApiVersions
{
    /**
     * @return list<ProducibleVersions>
     */
    public function producibleVersions(): array;
}
