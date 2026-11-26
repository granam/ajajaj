<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Authorization;

use Ajajaj\Authorization\Permission\PermissionRegistry;
use Ajajaj\Catalogue\Authorization\CataloguePermissions;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The wiring, asserted against the real container rather than a hand-built vocabulary.
 *
 * PermissionRegistryTest proves the union is computed correctly from declarations it is
 * handed. This proves declarations actually arrive — that `_instanceof` tags them, that the
 * tagged iterator collects them, and that a module implementing the interface therefore
 * needs to do nothing else. Those are different failures: the first is arithmetic, the
 * second is configuration, and configuration is the one that breaks silently.
 */
class DeclaredPermissionsReachTheRegistryTest extends KernelTestCase
{
    private function registry(): PermissionRegistry
    {
        self::bootKernel();

        // No narrowing assert: phpstan-symfony resolves the service id to its class from the
        // compiled container, so one would be a claim the analyser has already proved.
        return self::getContainer()->get('test.ajajaj.authorization.permission_vocabulary');
    }

    #[Test]
    public function the_catalogue_declares_its_own_permissions_through_the_interface(): void
    {
        $registry = $this->registry();

        foreach (new CataloguePermissions()->permissions() as $permission) {
            self::assertTrue(
                $registry->has($permission->name()),
                \sprintf('%s should have reached the vocabulary', $permission->name()),
            );
        }
    }

    /**
     * The property the whole mechanism exists for: a declaration from outside
     * Ajajaj\Catalogue widens the vocabulary without any core file naming it.
     */
    #[Test]
    public function a_declaration_from_outside_the_catalogue_widens_the_vocabulary(): void
    {
        $registry = $this->registry();

        self::assertTrue($registry->has('wishlist.wishlist:write'));
        self::assertTrue($registry->has('wishlist.share:*'));
    }

    #[Test]
    public function a_name_nobody_declared_is_not_in_the_vocabulary(): void
    {
        self::assertFalse($this->registry()->has('catalogue.product:publish'));
    }
}
