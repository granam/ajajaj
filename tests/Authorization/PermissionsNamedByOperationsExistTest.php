<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Authorization;

use Ajajaj\Authorization\RequiresPermission;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * That every permission an operation requires is one some module declared.
 *
 * The mitigation for a stringly-typed requirement. `extraProperties` takes a constant
 * expression, so the permission is written as a string and a typo compiles — and the failure
 * it produces is the confusing kind: the listener throws on an undeclared name, so the endpoint
 * refuses *everyone*, including the people who hold the permission it meant to name.
 *
 * Shopware validates the same thing with a PHPStan rule, which is the stronger tool; this is
 * the cheap version that catches the same mistake before it ships, by asking the two sources
 * the same question.
 */
final class PermissionsNamedByOperationsExistTest extends KernelTestCase
{
    #[Test]
    public function every_permission_an_operation_requires_is_declared(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        // No narrowing asserts: phpstan-symfony resolves each id to its class from the
        // compiled container, so one would restate what the analyser has already proved.
        $vocabulary = $container->get('test.ajajaj.authorization.permission_vocabulary');
        $resourceNames = $container->get('test.api_platform.metadata.resource.name_collection_factory');
        $metadata = $container->get('test.api_platform.metadata.resource.metadata_collection_factory');

        $required = [];

        foreach ($resourceNames->create() as $resourceClass) {
            foreach ($metadata->create($resourceClass) as $resource) {
                foreach ($resource->getOperations() ?? [] as $operationName => $operation) {
                    $permission = $operation->getExtraProperties()[RequiresPermission::KEY] ?? null;

                    if (\is_string($permission)) {
                        $required[$permission][] = (string) $operationName;
                    }
                }
            }
        }

        // The catalogue's two write operations. Asserted so this test cannot pass by finding
        // nothing — which is what it would do if extraProperties were renamed.
        self::assertNotSame([], $required, 'No operation requires any permission, which cannot be right.');

        foreach ($required as $permission => $operations) {
            self::assertTrue(
                $vocabulary->has($permission),
                \sprintf(
                    'Operation(s) %s require "%s", which no module declares. Either it is '
                    . 'misspelled, or the module owning it does not implement DeclaresPermissions.',
                    \implode(', ', $operations),
                    $permission,
                ),
            );
        }
    }
}
