<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api\VersionSupport;

use Ajajaj\Api\ApiVersion;
use Ajajaj\Api\VersionSupport\DeclaresApiVersions;
use Ajajaj\Api\VersionSupport\Exceptions\DeclaredOperationNotFound;
use Ajajaj\Api\VersionSupport\ProducibleVersions;
use Ajajaj\Api\VersionSupport\VersionDeclarationRoutesCacheWarmer;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerAggregate;
use Symfony\Component\Routing\RouterInterface;

class VersionDeclarationRoutesCacheWarmerTest extends KernelTestCase
{
    #[Test]
    public function a_declaration_naming_no_route_fails_the_warmup_by_name(): void
    {
        $warmer = new VersionDeclarationRoutesCacheWarmer(
            self::getContainer()->get(RouterInterface::class),
            [new DeclaresVersionsOfMisspelledOperation()],
        );

        try {
            $warmer->warmUp(\sys_get_temp_dir());
        } catch (DeclaredOperationNotFound $notFound) {
            self::assertSame('_api_/product_get', $notFound->operation);
            self::assertStringContainsString(DeclaresVersionsOfMisspelledOperation::class, $notFound->getMessage());

            return;
        }

        self::fail('A declaration narrowing no route must not pass unnoticed.');
    }

    /** Every declaration of this deployment, the core ones included, names a real route. */
    #[Test]
    public function every_declaration_of_this_deployment_names_a_route(): void
    {
        $warmer = self::getContainer()->get(VersionDeclarationRoutesCacheWarmer::class);

        self::assertFalse($warmer->isOptional());
        self::assertSame([], $warmer->warmUp(\sys_get_temp_dir()));
    }

    /** Without the tag nothing runs it, and a misspelled declaration would pass every build. */
    #[Test]
    public function cache_warmup_runs_it(): void
    {
        $aggregate = self::getContainer()->get('cache_warmer');
        $warmers = new \ReflectionProperty(CacheWarmerAggregate::class, 'warmers')->getValue($aggregate);
        self::assertIsIterable($warmers);

        $classes = [];

        foreach ($warmers as $warmer) {
            self::assertIsObject($warmer);
            $classes[] = $warmer::class;
        }

        self::assertContains(VersionDeclarationRoutesCacheWarmer::class, $classes);
    }
}

readonly class DeclaresVersionsOfMisspelledOperation implements DeclaresApiVersions
{
    public function producibleVersions(): array
    {
        return [new ProducibleVersions('_api_/product_get', [ApiVersion::V1])];
    }
}
