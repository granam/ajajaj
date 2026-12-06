<?php

declare(strict_types=1);

namespace Ajajaj\Api;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operations;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use Symfony\Component\Serializer\Encoder\EncoderInterface;

/**
 * API Platform declares the formats it ships (`jsonld`, `jsonapi` on `Error`), not the ones
 * installed here, and its negotiation then picked one and 500ed. Narrowing the metadata keeps
 * every consumer, our negotiation included, from seeing a format nothing can encode.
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
            $collection[$index] = $this->narrowResource($resource);
        }

        return $collection;
    }

    private function narrowResource(ApiResource $resource): ApiResource
    {
        $resource = $resource->withOutputFormats($this->encodable($resource->getOutputFormats()));
        $operations = $resource->getOperations();

        if ($operations === null) {
            return $resource;
        }

        $narrowed = [];

        foreach ($operations as $name => $operation) {
            $narrowed[$name] = $this->narrowOperation($operation);
        }

        return $resource->withOperations(new Operations($narrowed));
    }

    private function narrowOperation(HttpOperation $operation): HttpOperation
    {
        return $operation->withOutputFormats($this->encodable($operation->getOutputFormats()));
    }

    /**
     * Null, not an empty list, when nothing is left: API Platform then falls back to the
     * configured `formats` or `error_formats`, while `[]` leaves it no format to answer with.
     * The formats factory has already normalised every declaration into this shape.
     *
     * @return array<string, list<string>>|null
     */
    private function encodable(mixed $declared): ?array
    {
        if (!\is_array($declared)) {
            return null;
        }

        $encodable = [];

        foreach ($declared as $format => $mediaTypes) {
            if (\is_string($format) && \is_array($mediaTypes) && $this->canEncode($format)) {
                $encodable[$format] = \array_values(\array_filter($mediaTypes, \is_string(...)));
            }
        }

        return $encodable === [] ? null : $encodable;
    }

    /**
     * `html` has no serializer encoder, yet `/errors/{status}` serves it: Symfony's error
     * renderer writes the page.
     */
    private function canEncode(string $format): bool
    {
        return $format === 'html' || ($this->encoder)()->supportsEncoding($format);
    }
}
