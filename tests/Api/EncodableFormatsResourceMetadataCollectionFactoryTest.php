<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\State\ApiResource\Error;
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

        $resourceClasses = [...$resourceNames->create(), Error::class, ValidationException::class];

        foreach ($resourceClasses as $resourceClass) {
            foreach ($metadata->create($resourceClass) as $resource) {
                $declarations = [$resourceClass => $resource->getOutputFormats()];

                foreach ($resource->getOperations() ?? [] as $operationName => $operation) {
                    $declarations[$resourceClass . '::' . $operationName] = $operation->getOutputFormats();
                }

                foreach ($declarations as $where => $outputFormats) {
                    foreach (\is_array($outputFormats) ? \array_keys($outputFormats) : [] as $format) {
                        self::assertTrue(
                            $format === 'html' || $serializer->supportsEncoding((string) $format),
                            \sprintf('%s declares "%s", which nothing here can encode.', $where, $format),
                        );
                    }
                }
            }
        }
    }

    /**
     * The other direction: stripping must not take what the route does serve, `html`
     * included, though no serializer encoder handles it.
     */
    #[Test]
    public function the_error_resource_keeps_every_format_it_can_serve(): void
    {
        self::bootKernel();
        $metadata = self::getContainer()->get('test.api_platform.metadata.resource.metadata_collection_factory');

        $errors = $metadata->create(Error::class);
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
}
