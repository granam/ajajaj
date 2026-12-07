<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Api;

use Ajajaj\Api\ApiVersion;
use Ajajaj\Api\VersionSupport\DeclaresApiVersions;
use Ajajaj\Api\VersionSupport\ProducibleVersions;

/** The versions the catalogue's providers, presenters and writers can produce. */
readonly class CatalogueApiVersions implements DeclaresApiVersions
{
    public function producibleVersions(): array
    {
        return [
            new ProducibleVersions(ProductResource::COLLECTION_OPERATION, [ApiVersion::V1]),
            new ProducibleVersions(ProductResource::ITEM_OPERATION, [ApiVersion::V1]),
            new ProducibleVersions(ProductResource::CREATE_OPERATION, [ApiVersion::V1]),
            new ProducibleVersions(ProductResource::PATCH_OPERATION, [ApiVersion::V1]),
            // REPLACE_OPERATION stays undeclared, so it claims every version, V2 included once one
            // exists: it has a route only where PUT is offered, a declaration naming no route fails
            // the cache warmup, and a declaration is built with `new` so it cannot read the switch.
        ];
    }
}
