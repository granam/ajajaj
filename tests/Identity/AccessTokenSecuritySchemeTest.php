<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Identity;

use Ajajaj\Authorization\RequiresPermission;
use Ajajaj\Identity\Api\AccessTokenSecuritySchemeOpenApiFactory;
use Ajajaj\Tests\ResponseBody;
use Ajajaj\Tests\WorkerModeWebTestCase;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * That the documentation says how to send the access token, and on exactly the operations
 * that need one: Swagger UI's Authorize dialog and its padlocks are built from this.
 */
class AccessTokenSecuritySchemeTest extends WorkerModeWebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    #[Test]
    public function the_access_token_is_published_as_a_jwt_bearer_scheme(): void
    {
        $specification = $this->publishedSpecification();
        $components = $specification['components'] ?? null;
        self::assertIsArray($components);
        $schemes = $components['securitySchemes'] ?? null;
        self::assertIsArray($schemes);
        $scheme = $schemes[AccessTokenSecuritySchemeOpenApiFactory::NAME] ?? null;
        self::assertIsArray($scheme);

        self::assertSame('http', $scheme['type'] ?? null);
        self::assertSame('bearer', $scheme['scheme'] ?? null);
        self::assertSame('JWT', $scheme['bearerFormat'] ?? null);
        self::assertIsString($scheme['description'] ?? null);
        self::assertStringContainsString('JWT', $scheme['description']);
        self::assertSame([], $specification['security'] ?? [], 'A global requirement would mark the public catalogue as needing a credential.');
    }

    /**
     * Compared both ways, so a new write operation cannot ship without its padlock and a public
     * one cannot gain one.
     */
    #[Test]
    public function exactly_the_operations_requiring_a_permission_ask_for_the_token(): void
    {
        $paths = $this->publishedSpecification()['paths'] ?? null;
        self::assertIsArray($paths);
        $container = self::getContainer();
        $resourceNames = $container->get('test.api_platform.metadata.resource.name_collection_factory');
        $metadata = $container->get('test.api_platform.metadata.resource.metadata_collection_factory');

        $compared = ['public' => 0, 'protected' => 0];

        foreach ($resourceNames->create() as $resourceClass) {
            foreach ($metadata->create($resourceClass) as $resource) {
                foreach ($resource->getOperations() ?? [] as $operationName => $operation) {
                    if ($operation->getOpenapi() === false) {
                        continue;
                    }

                    $path = \str_replace('{._format}', '', (string) $operation->getUriTemplate());
                    $pathItem = $paths[$path] ?? null;
                    self::assertIsArray($pathItem, \sprintf('%s (%s) is not in the published documentation.', $operationName, $path));
                    $documented = $pathItem[\strtolower($operation->getMethod())] ?? null;
                    self::assertIsArray($documented, \sprintf('%s (%s) is not in the published documentation.', $operationName, $path));

                    $security = $documented['security'] ?? [];
                    self::assertIsArray($security);

                    if (isset($operation->getExtraProperties()[RequiresPermission::KEY])) {
                        ++$compared['protected'];
                        self::assertSame(
                            [[AccessTokenSecuritySchemeOpenApiFactory::NAME => []]],
                            $security,
                            \sprintf('%s requires a permission, so its openapi: must name the access token scheme.', $operationName),
                        );
                    } else {
                        ++$compared['public'];
                        self::assertNotContains(
                            [AccessTokenSecuritySchemeOpenApiFactory::NAME => []],
                            $security,
                            \sprintf('%s is public, so it must not ask for a token.', $operationName),
                        );
                    }
                }
            }
        }

        self::assertGreaterThan(0, $compared['protected'], 'No operation requires a permission, which cannot be right.');
        self::assertGreaterThan(0, $compared['public'], 'No public operation was compared, which cannot be right.');
    }

    /**
     * @return array<string, mixed>
     */
    private function publishedSpecification(): array
    {
        $this->client->request('GET', '/openapi.json');

        return ResponseBody::json($this->client->getResponse());
    }
}
