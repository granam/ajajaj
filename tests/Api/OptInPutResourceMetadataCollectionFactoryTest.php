<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api;

use Ajajaj\Api\OptInPutResourceMetadataCollectionFactory;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operations;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class OptInPutResourceMetadataCollectionFactoryTest extends KernelTestCase
{
    #[Test]
    public function off_removes_a_put_however_it_was_declared_and_keeps_the_rest(): void
    {
        $factory = new OptInPutResourceMetadataCollectionFactory(self::declaring(), offersPut: false);

        self::assertSame(['read', 'change'], $this->operationNames($factory));
    }

    #[Test]
    public function on_keeps_every_operation(): void
    {
        $factory = new OptInPutResourceMetadataCollectionFactory(self::declaring(), offersPut: true);

        self::assertSame(
            ['read', 'replace', 'replace_by_method', 'replace_in_lowercase', 'change'],
            $this->operationNames($factory),
        );
    }

    /**
     * Every source of operations API Platform ships (attributes, the YAML, XML and PHP extractors,
     * mutators) sits inside the cache, so wrapping it is what makes a PUT from any of them removable.
     */
    #[Test]
    public function it_wraps_the_cache_that_every_source_sits_inside(): void
    {
        self::bootKernel();

        self::assertInstanceOf(
            OptInPutResourceMetadataCollectionFactory::class,
            self::service('test.api_platform.metadata.resource.metadata_collection_factory.cached'),
        );
    }

    /**
     * Untyped on purpose: with a literal id PHPStan takes the answer from the compiled container,
     * which is the very thing this test checks.
     */
    private static function service(string $id): object
    {
        return self::getContainer()->get($id);
    }

    /**
     * @return list<string>
     */
    private function operationNames(ResourceMetadataCollectionFactoryInterface $factory): array
    {
        $names = [];

        foreach ($factory->create(\stdClass::class) as $resource) {
            foreach ($resource->getOperations() ?? [] as $name => $operation) {
                $names[] = (string) $name;
            }
        }

        return $names;
    }

    private static function declaring(): ResourceMetadataCollectionFactoryInterface
    {
        return new readonly class implements ResourceMetadataCollectionFactoryInterface {
            public function create(string $resourceClass): ResourceMetadataCollection
            {
                return new ResourceMetadataCollection($resourceClass, [
                    new ApiResource()->withOperations(new Operations([
                        'read' => new Get(name: 'read'),
                        'replace' => new Put(name: 'replace'),
                        'replace_by_method' => new HttpOperation(method: HttpOperation::METHOD_PUT, name: 'replace_by_method'),
                        'replace_in_lowercase' => new HttpOperation(method: 'put', name: 'replace_in_lowercase'),
                        'change' => new Patch(name: 'change'),
                    ])),
                ]);
            }
        };
    }
}
