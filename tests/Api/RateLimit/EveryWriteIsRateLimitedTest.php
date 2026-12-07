<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api\RateLimit;

use Ajajaj\Api\RateLimit\RateLimited;
use Ajajaj\Authorization\RequiresPermission;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\OpenApi\Model\Operation as OperationModel;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The limit is declared per operation, so a write endpoint that forgets to declare it ships
 * unlimited: every write says true or false, and false is a decision someone wrote down. A
 * limited operation must name a permission, or anonymous callers reach the limiter with no
 * identity to count against.
 */
class EveryWriteIsRateLimitedTest extends KernelTestCase
{
    private const array SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    #[Test]
    public function every_write_operation_decides_on_the_rate_limit(): void
    {
        $writes = $this->operations(
            static fn(HttpOperation $operation): bool => !\in_array($operation->getMethod(), self::SAFE_METHODS, true),
        );

        self::assertNotSame([], $writes, 'No write operation was found, so this test checked nothing.');

        foreach ($writes as $name => $operation) {
            self::assertIsBool(
                $operation->getExtraProperties()[RateLimited::KEY] ?? null,
                \sprintf('Write operation "%s" does not declare RateLimited::KEY, true or false, so it is unlimited by omission.', $name),
            );
        }
    }

    #[Test]
    public function every_rate_limited_operation_requires_a_permission(): void
    {
        $limited = $this->operations(
            static fn(HttpOperation $operation): bool => ($operation->getExtraProperties()[RateLimited::KEY] ?? false) === true,
        );

        self::assertNotSame([], $limited, 'No rate-limited operation was found, so this test checked nothing.');

        foreach ($limited as $name => $operation) {
            self::assertIsString(
                $operation->getExtraProperties()[RequiresPermission::KEY] ?? null,
                \sprintf('Rate-limited operation "%s" requires no permission, so an anonymous caller would reach the limiter.', $name),
            );
        }
    }

    /**
     * Written by hand per operation, so a merge can drop it from one silently, as it once did.
     */
    #[Test]
    public function every_rate_limited_operation_documents_its_429(): void
    {
        $limited = $this->operations(
            static fn(HttpOperation $operation): bool => ($operation->getExtraProperties()[RateLimited::KEY] ?? false) === true,
        );

        foreach ($limited as $name => $operation) {
            $openapi = $operation->getOpenapi();
            self::assertInstanceOf(OperationModel::class, $openapi, $name);
            self::assertArrayHasKey('429', $openapi->getResponses() ?? [], \sprintf('Rate-limited operation "%s" does not document its 429.', $name));
        }
    }

    /**
     * @param \Closure(HttpOperation): bool $matching
     *
     * @return array<string, HttpOperation>
     */
    private function operations(\Closure $matching): array
    {
        self::bootKernel();
        $container = self::getContainer();
        $resourceNames = $container->get('test.api_platform.metadata.resource.name_collection_factory');
        $metadata = $container->get('test.api_platform.metadata.resource.metadata_collection_factory');

        $found = [];

        foreach ($resourceNames->create() as $resourceClass) {
            foreach ($metadata->create($resourceClass) as $resource) {
                foreach ($resource->getOperations() ?? [] as $operationName => $operation) {
                    if ($matching($operation)) {
                        $found[(string) $operationName] = $operation;
                    }
                }
            }
        }

        return $found;
    }
}
