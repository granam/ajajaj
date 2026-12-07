<?php

declare(strict_types=1);

namespace Ajajaj\Api;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operations;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;

/**
 * Removes every PUT operation unless the deployment offers PUT, by method rather than by class,
 * so a plain `HttpOperation` with `method: 'PUT'` goes too, whatever its letter case: the router
 * upper-cases `put` into a live route while OpenAPI skips it, so it would be live and undocumented.
 *
 * Removed from the metadata rather than hidden from the documentation: routes and OpenAPI are
 * both built from it, so the verb is absent from both, and a live route nobody documented
 * cannot exist.
 */
readonly class OptInPutResourceMetadataCollectionFactory implements ResourceMetadataCollectionFactoryInterface
{
    public function __construct(
        private ResourceMetadataCollectionFactoryInterface $decorated,
        private bool $offersPut,
    ) {}

    public function create(string $resourceClass): ResourceMetadataCollection
    {
        $collection = $this->decorated->create($resourceClass);

        if ($this->offersPut) {
            return $collection;
        }

        $resources = [];

        foreach ($collection as $resource) {
            $operations = $resource->getOperations();

            if ($operations === null) {
                $resources[] = $resource;

                continue;
            }

            $kept = [];

            foreach ($operations as $name => $operation) {
                if (\strtoupper($operation->getMethod()) !== HttpOperation::METHOD_PUT) {
                    $kept[$name] = $operation;
                }
            }

            $resources[] = $resource->withOperations(new Operations($kept));
        }

        return new ResourceMetadataCollection($resourceClass, $resources);
    }
}
