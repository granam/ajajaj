<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api;

use ApiPlatform\Metadata\ErrorResource;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\State\ApiResource\Error as ErrorApiResource;
use ApiPlatform\Validator\Exception\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Asked through the factory every consumer uses, so a decorator that left the chain, or sat
 * where the formats are not filled in yet, fails here rather than as a 500 on one route.
 */
class EncodableFormatsResourceMetadataCollectionFactoryTest extends KernelTestCase
{
    #[Test]
    public function no_resource_or_operation_declares_a_format_without_an_encoder(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $resourceNames = $container->get('test.api_platform.metadata.resource.name_collection_factory');
        $metadata = $container->get('test.api_platform.metadata.resource.metadata_collection_factory');
        $serializer = $container->get('serializer');

        $resourceClasses = [...$resourceNames->create(), ErrorApiResource::class, ValidationException::class];

        foreach ($resourceClasses as $resourceClass) {
            foreach ($metadata->create($resourceClass) as $resource) {
                // Only an error resource's own list is read once the operations are filled in.
                $declarations = $resource instanceof ErrorResource ? [$resourceClass => $resource->getOutputFormats()] : [];

                foreach ($resource->getOperations() ?? [] as $operationName => $operation) {
                    $declarations[$resourceClass . '::' . $operationName] = $operation->getOutputFormats();
                }

                foreach ($declarations as $where => $outputFormats) {
                    $formats = \is_array($outputFormats) ? \array_keys($outputFormats) : [];

                    // A bare format name at resource level is left as written; only a key is a format.
                    foreach (\array_filter($formats, \is_string(...)) as $format) {
                        self::assertTrue(
                            $format === 'html' || $serializer->supportsEncoding($format),
                            \sprintf('%s declares "%s", which nothing here can encode.', $where, $format),
                        );
                    }
                }
            }
        }
    }

    /**
     * The other direction: stripping must not take what a route does serve, `html` and `xml`
     * on the error route included, though no serializer encoder handles `html`.
     */
    #[Test]
    public function the_error_resource_keeps_every_format_it_can_serve(): void
    {
        self::bootKernel();
        $metadata = self::getContainer()->get('test.api_platform.metadata.resource.metadata_collection_factory');

        $errors = $metadata->create(ErrorApiResource::class);
        $served = $errors->getOperation('_api_errors');
        $stripped = $errors->getOperation('_api_errors_hydra');
        self::assertInstanceOf(HttpOperation::class, $served);
        self::assertInstanceOf(HttpOperation::class, $stripped);

        $outputFormats = $served->getOutputFormats();

        self::assertIsArray($outputFormats);
        self::assertSame(['html', 'json', 'xml'], \array_keys($outputFormats));
        self::assertSame(['application/problem+json', 'application/json'], $outputFormats['json']);

        // Every format it declared is gone, so it falls back to the configured error formats.
        self::assertNull($stripped->getOutputFormats());
    }

    #[Test]
    public function our_own_operations_keep_the_configured_json_formats(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $resourceNames = $container->get('test.api_platform.metadata.resource.name_collection_factory');
        $metadata = $container->get('test.api_platform.metadata.resource.metadata_collection_factory');
        $configured = $container->getParameter('api_platform.formats');

        $checked = 0;

        foreach ($resourceNames->create() as $resourceClass) {
            if (!\str_starts_with($resourceClass, 'Ajajaj\\')) {
                continue;
            }

            foreach ($metadata->create($resourceClass) as $resource) {
                foreach ($resource->getOperations() ?? [] as $operationName => $operation) {
                    $outputFormats = $operation->getOutputFormats();
                    self::assertIsArray($outputFormats, (string) $operationName);
                    self::assertSame($configured['json'], $outputFormats['json'] ?? null, (string) $operationName);
                    ++$checked;
                }
            }
        }

        self::assertGreaterThan(0, $checked);
    }
}
