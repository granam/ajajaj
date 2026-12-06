<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Api\VersionSupport;

use Ajajaj\Api\ApiVersion;
use Ajajaj\Api\VersionSupport\ApiVersionSupport;
use Ajajaj\Api\VersionSupport\ApiVersionSupportPass;
use Ajajaj\Api\VersionSupport\DeclaredApiVersionSupport;
use Ajajaj\Api\VersionSupport\DeclaresApiVersions;
use Ajajaj\Api\VersionSupport\Exceptions\OperationVersionsDisagree;
use Ajajaj\Api\VersionSupport\ProducibleVersions;
use Ajajaj\Catalogue\Api\CatalogueApiVersions;
use Ajajaj\Catalogue\Api\ProductResource;
use Ajajaj\Controller\ApiEntrypointController;
use Ajajaj\Controller\EntrypointApiVersions;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * With one version there is little to intersect, so the narrowing is shown at the only
 * granularity it has today: a declaration of no version leaves an operation nothing to produce.
 */
class DeclaredApiVersionSupportTest extends KernelTestCase
{
    #[Test]
    public function an_operation_produces_what_every_declaration_naming_it_allows(): void
    {
        $support = new DeclaredApiVersionSupport([
            self::declaring(new ProducibleVersions('products', [ApiVersion::V1])),
            self::declaring(new ProducibleVersions('products', ApiVersion::cases())),
        ]);

        self::assertSame([ApiVersion::V1], $support->versionsFor('products'));
    }

    #[Test]
    public function an_operation_nobody_declared_produces_every_version_core_knows(): void
    {
        $support = new DeclaredApiVersionSupport([
            self::declaring(new ProducibleVersions('products', [ApiVersion::V1])),
        ]);

        self::assertSame(ApiVersion::cases(), $support->versionsFor('_api_errors'));
        self::assertSame(ApiVersion::cases(), new DeclaredApiVersionSupport()->commonVersions());
    }

    #[Test]
    public function declarations_leaving_an_operation_no_common_version_name_every_participant(): void
    {
        $producesV1 = self::declaring(new ProducibleVersions('products', [ApiVersion::V1]));
        $producesNothing = new ProducesNothingOnProducts();

        try {
            new DeclaredApiVersionSupport([$producesV1, $producesNothing]);
        } catch (OperationVersionsDisagree $disagreement) {
            self::assertSame('products', $disagreement->operation);
            self::assertSame([], $disagreement->common);
            self::assertStringContainsString($producesV1::class . ' declares v1', $disagreement->getMessage());
            self::assertStringContainsString(
                ProducesNothingOnProducts::class . ' declares no version',
                $disagreement->getMessage(),
            );
            self::assertStringContainsString('no version at all', $disagreement->getMessage());

            return;
        }

        self::fail('An operation no participant agrees on must fail the build.');
    }

    #[Test]
    public function a_disagreement_on_one_operation_leaves_no_other_unchecked(): void
    {
        $this->expectException(OperationVersionsDisagree::class);

        new DeclaredApiVersionSupport([
            self::declaring(
                new ProducibleVersions('products', [ApiVersion::V1]),
                new ProducibleVersions('product', []),
            ),
        ]);
    }

    #[Test]
    public function the_container_build_fails_on_a_disagreement(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('plugin.produces_nothing', new Definition(ProducesNothingOnProducts::class)
            ->addTag(ApiVersionSupportPass::TAG));

        try {
            new ApiVersionSupportPass()->process($container);
        } catch (OperationVersionsDisagree $disagreement) {
            self::assertStringContainsString(ProducesNothingOnProducts::class, $disagreement->getMessage());

            return;
        }

        self::fail('The pass must build the declarations, so a disagreement stops the build.');
    }

    #[Test]
    public function core_and_the_catalogue_declare_through_the_interface_a_plugin_uses(): void
    {
        $support = self::getContainer()->get(ApiVersionSupport::class);
        $declared = [
            ApiEntrypointController::ROUTE,
            ProductResource::COLLECTION_OPERATION,
            ProductResource::ITEM_OPERATION,
            ProductResource::CREATE_OPERATION,
            ProductResource::PATCH_OPERATION,
        ];

        foreach ($declared as $operation) {
            self::assertSame([ApiVersion::V1], $support->versionsFor($operation), $operation);
        }

        $collected = self::getContainer()->get('ajajaj.test.collected_version_declarations');
        self::assertContains(EntrypointApiVersions::class, $collected->classes());
        self::assertContains(CatalogueApiVersions::class, $collected->classes());
    }

    private static function declaring(ProducibleVersions ...$producible): DeclaresApiVersions
    {
        return new readonly class (\array_values($producible)) implements DeclaresApiVersions {
            /**
             * @param list<ProducibleVersions> $producible
             */
            public function __construct(private array $producible) {}

            public function producibleVersions(): array
            {
                return $this->producible;
            }
        };
    }
}

/** Named, so the pass can build it and a message can be asserted to name it. */
readonly class ProducesNothingOnProducts implements DeclaresApiVersions
{
    public function producibleVersions(): array
    {
        return [new ProducibleVersions('products', [])];
    }
}
