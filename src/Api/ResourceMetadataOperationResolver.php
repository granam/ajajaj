<?php

declare(strict_types=1);

namespace Ajajaj\Api;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Builds the operation from the two attributes the router does set, the way API Platform's own
 * IriConverter does.
 */
readonly class ResourceMetadataOperationResolver implements OperationResolver
{
    public function __construct(
        private ResourceMetadataCollectionFactoryInterface $resourceMetadata,
    ) {}

    public function resolve(Request $request): ?HttpOperation
    {
        $resourceClass = $request->attributes->get('_api_resource_class');
        $operationName = $request->attributes->get('_api_operation_name');

        if (!\is_string($resourceClass) || !\is_string($operationName)) {
            return null;
        }

        $operation = $this->resourceMetadata->create($resourceClass)->getOperation($operationName);

        return $operation instanceof HttpOperation ? $operation : null;
    }
}
