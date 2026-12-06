<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api;

use Ajajaj\Api\EncodableFormatsResourceMetadataCollectionFactory;
use Ajajaj\Api\Exceptions\OperationOffersUnencodableFormat;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Error as ErrorMetadata;
use ApiPlatform\Metadata\ErrorResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Serializer;

class EncodableFormatsNarrowingTest extends TestCase
{
    #[Test]
    public function an_ordinary_operation_declaring_an_unencodable_format_fails_the_build(): void
    {
        $this->expectException(OperationOffersUnencodableFormat::class);
        $this->expectExceptionMessage('(jsonld)');

        $this->narrowed(new ApiResource(operations: [
            new Get(name: 'get', outputFormats: ['jsonld' => ['application/ld+json'], 'json' => ['application/json']]),
        ]));
    }

    #[Test]
    public function an_ordinary_operation_with_html_or_nothing_is_unchanged(): void
    {
        $resource = $this->narrowed(new ApiResource(operations: [
            new Get(name: 'html', outputFormats: ['html' => ['text/html'], 'json' => ['application/json']]),
            new Get(name: 'none', outputFormats: []),
        ]));

        self::assertSame(
            ['html' => ['text/html'], 'json' => ['application/json']],
            $this->operation($resource, 'html')->getOutputFormats(),
        );
        self::assertSame([], $this->operation($resource, 'none')->getOutputFormats());
    }

    #[Test]
    public function an_error_operation_is_narrowed(): void
    {
        $resource = $this->narrowed(new ApiResource(operations: [
            new ErrorMetadata(name: 'error', outputFormats: [
                'html' => ['text/html'],
                'jsonld' => ['application/ld+json'],
                'json' => ['application/problem+json'],
            ]),
        ]));

        self::assertSame(
            ['html' => ['text/html'], 'json' => ['application/problem+json']],
            $this->operation($resource, 'error')->getOutputFormats(),
        );
    }

    #[Test]
    public function an_error_operation_left_with_no_format_falls_back(): void
    {
        $resource = $this->narrowed(new ApiResource(operations: [
            new ErrorMetadata(name: 'hydra', outputFormats: ['jsonld' => ['application/ld+json']]),
        ]));

        self::assertNull($this->operation($resource, 'hydra')->getOutputFormats());
    }

    #[Test]
    public function an_empty_error_operation_stays_empty(): void
    {
        $resource = $this->narrowed(new ApiResource(operations: [
            new ErrorMetadata(name: 'none', outputFormats: []),
        ]));

        self::assertSame([], $this->operation($resource, 'none')->getOutputFormats());
    }

    /**
     * A resource-level declaration reaches here as written, not normalised, and only an error
     * resource's is read once the operations are filled in.
     */
    #[Test]
    public function an_error_resource_map_is_narrowed_and_anything_else_left_alone(): void
    {
        $map = $this->narrowed(new ErrorResource(
            outputFormats: ['json' => 'application/json', 'jsonld' => 'application/ld+json'],
        ));
        $list = $this->narrowed(new ErrorResource(outputFormats: ['json', 'jsonld']));
        $mixed = $this->narrowed(new ErrorResource(outputFormats: ['jsonproblem', 'jsonld' => 'application/ld+json']));
        $ordinary = $this->narrowed(new ApiResource(outputFormats: ['jsonld' => 'application/ld+json']));

        self::assertSame(['json' => ['application/json']], $map->getOutputFormats());
        self::assertSame(['json', 'jsonld'], $list->getOutputFormats());
        self::assertSame(['jsonproblem', 'jsonld' => 'application/ld+json'], $mixed->getOutputFormats());
        self::assertSame(['jsonld' => 'application/ld+json'], $ordinary->getOutputFormats());
    }

    private function narrowed(ApiResource $resource): ApiResource
    {
        $decorated = $this->createStub(ResourceMetadataCollectionFactoryInterface::class);
        $decorated->method('create')->willReturn(new ResourceMetadataCollection('App\Thing', [$resource]));

        $factory = new EncodableFormatsResourceMetadataCollectionFactory(
            $decorated,
            static fn(): Serializer => new Serializer([], [new JsonEncoder(), new XmlEncoder()]),
        );

        $narrowed = $factory->create('App\Thing')[0];
        self::assertInstanceOf(ApiResource::class, $narrowed);

        return $narrowed;
    }

    private function operation(ApiResource $resource, string $name): HttpOperation
    {
        foreach ($resource->getOperations() ?? [] as $operationName => $operation) {
            if ($operationName === $name) {
                return $operation;
            }
        }

        self::fail(\sprintf('No operation "%s".', $name));
    }
}
