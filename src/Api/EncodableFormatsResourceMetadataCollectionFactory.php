<?php

declare(strict_types=1);

namespace Ajajaj\Api;

use Ajajaj\Api\Exceptions\OperationOffersUnencodableFormat;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Error as ErrorMetadata;
use ApiPlatform\Metadata\ErrorResource;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operations;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use Symfony\Component\Serializer\Encoder\EncoderInterface;

/**
 * API Platform's error operations declare the formats it ships (`jsonld`, `jsonapi`), not the
 * ones installed here, and its negotiation then picked one and 500ed. They are narrowed; any
 * other operation offering a format nothing can encode fails the build instead.
 */
readonly class EncodableFormatsResourceMetadataCollectionFactory implements ResourceMetadataCollectionFactoryInterface
{
    /**
     * @param \Closure(): EncoderInterface $encoder a closure because the serializer's own
     *                                              normalizers depend on this factory
     */
    public function __construct(
        private ResourceMetadataCollectionFactoryInterface $decorated,
        private \Closure $encoder,
    ) {}

    public function create(string $resourceClass): ResourceMetadataCollection
    {
        $collection = $this->decorated->create($resourceClass);

        foreach ($collection as $index => $resource) {
            $collection[$index] = $this->narrowResource($resourceClass, $resource);
        }

        return $collection;
    }

    private function narrowResource(string $resourceClass, ApiResource $resource): ApiResource
    {
        $declared = $resource->getOutputFormats();

        // OpenAPI reads an error resource's own list; a bare name needs the format registry.
        if ($resource instanceof ErrorResource && \is_array($declared) && $declared !== [] && $this->keysAreFormats($declared)) {
            $resource = $resource->withOutputFormats($this->encodable($declared));
        }

        $operations = $resource->getOperations();

        if ($operations === null) {
            return $resource;
        }

        $narrowed = [];

        foreach ($operations as $name => $operation) {
            $narrowed[$name] = $this->narrowOperation($resourceClass, (string) $name, $operation);
        }

        return $resource->withOperations(new Operations($narrowed));
    }

    private function narrowOperation(string $resourceClass, string $name, HttpOperation $operation): HttpOperation
    {
        $declared = $operation->getOutputFormats();

        if (!\is_array($declared) || $declared === []) {
            return $operation;
        }

        $encodable = $this->encodable($declared);

        if ($operation instanceof ErrorMetadata) {
            return $operation->withOutputFormats($encodable);
        }

        $unencodable = \array_diff(\array_map(\strval(...), \array_keys($declared)), \array_keys($encodable ?? []));

        if ($unencodable !== []) {
            throw new OperationOffersUnencodableFormat($resourceClass, $name, \array_values($unencodable));
        }

        return $operation;
    }

    /**
     * Null, not an empty list, when nothing is left: an error operation then falls back to
     * `error_formats`, while `[]` leaves it nothing to answer with.
     *
     * @param array<mixed> $declared
     *
     * @return array<string, list<string>>|null
     */
    private function encodable(array $declared): ?array
    {
        $encodable = [];

        foreach ($declared as $format => $mediaTypes) {
            if (\is_string($mediaTypes)) {
                $mediaTypes = [$mediaTypes];
            }

            if (\is_string($format) && \is_array($mediaTypes) && $this->canEncode($format)) {
                $encodable[$format] = \array_values(\array_filter($mediaTypes, \is_string(...)));
            }
        }

        return $encodable === [] ? null : $encodable;
    }

    /**
     * @param array<mixed> $declared
     */
    private function keysAreFormats(array $declared): bool
    {
        foreach (\array_keys($declared) as $key) {
            if (!\is_string($key)) {
                return false;
            }
        }

        return true;
    }

    /**
     * `html` has no serializer encoder, yet API Platform renders it without one: `ErrorProvider`
     * writes the `/errors/{status}` page, and Swagger UI answers it on other routes when enabled.
     */
    private function canEncode(string $format): bool
    {
        return $format === 'html' || ($this->encoder)()->supportsEncoding($format);
    }
}
