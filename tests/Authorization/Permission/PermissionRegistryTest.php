<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Authorization\Permission;

use Ajajaj\Authorization\Permission\CrudPermissions;
use Ajajaj\Authorization\Permission\DeclaresPermissions;
use Ajajaj\Authorization\Permission\Exceptions\PermissionDeclaredTwice;
use Ajajaj\Authorization\Permission\Exceptions\PermissionNotDeclared;
use Ajajaj\Authorization\Permission\Permission;
use Ajajaj\Authorization\Permission\PermissionRegistry;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The union, and the two ways it refuses: a name nobody declared, and a name two modules
 * declared.
 */
class PermissionRegistryTest extends TestCase
{
    #[Test]
    public function the_vocabulary_is_the_union_of_what_modules_declared(): void
    {
        $registry = new PermissionRegistry([
            self::declaring(CrudPermissions::for('catalogue', 'product')),
            self::declaring(CrudPermissions::for('wishlist', 'wishlist')),
        ]);

        self::assertTrue($registry->has('catalogue.product:write'));
        self::assertTrue($registry->has('wishlist.wishlist:read'));
        self::assertCount(6, $registry->all());
    }

    /**
     * Additive: a module arriving cannot invalidate a name that was already declared, which
     * is what lets a plugin widen the vocabulary without touching a core file.
     */
    #[Test]
    public function a_further_declaration_leaves_earlier_names_intact(): void
    {
        $catalogue = self::declaring(CrudPermissions::for('catalogue', 'product'));

        $before = new PermissionRegistry([$catalogue]);
        $after = new PermissionRegistry([$catalogue, self::declaring(CrudPermissions::for('wishlist', 'wishlist'))]);

        foreach ($before->permissionNames() as $name) {
            self::assertTrue($after->has($name), $name);
        }
    }

    #[Test]
    public function two_modules_declaring_one_name_is_refused(): void
    {
        $this->expectException(PermissionDeclaredTwice::class);
        // Both declaring classes are named, because the remedy is to rename one of them and
        // a message naming only the winner does not say which two are in conflict.
        $this->expectExceptionMessageMatches('/catalogue\.product:read/');

        new PermissionRegistry([
            self::declaring([Permission::fromName('catalogue.product:read')]),
            self::declaring([Permission::fromName('catalogue.product:read')]),
        ]);
    }

    /**
     * One module naming the same permission twice is one claim made twice, not two modules
     * disagreeing — so it is not a collision, and refusing it would make a declaration
     * composed from two overlapping generated sets fail for no reason.
     */
    #[Test]
    public function one_module_repeating_itself_is_not_a_collision(): void
    {
        $registry = new PermissionRegistry([
            self::declaring([
                Permission::fromName('catalogue.product:read'),
                Permission::fromName('catalogue.product:read'),
            ]),
        ]);

        self::assertSame(['catalogue.product:read'], $registry->permissionNames());
    }

    #[Test]
    public function a_name_nobody_declared_is_refused_and_the_message_says_where_to_look(): void
    {
        $registry = new PermissionRegistry([self::declaring(CrudPermissions::for('catalogue', 'product'))]);

        $this->expectException(PermissionNotDeclared::class);
        $this->expectExceptionMessageMatches('/DeclaresPermissions/');

        $registry->named('catalogue.prodcut:write');
    }

    #[Test]
    public function an_empty_vocabulary_declares_nothing_rather_than_everything(): void
    {
        self::assertSame([], new PermissionRegistry()->permissionNames());
        self::assertFalse(new PermissionRegistry()->has('catalogue.product:write'));
    }

    /**
     * @param list<Permission> $permissions
     */
    private static function declaring(array $permissions): DeclaresPermissions
    {
        // Two calls to this method return two *instances*, which is what makes them count as
        // two modules. They do not have two class names — every anonymous class from one
        // `new class` expression shares one — and the vocabulary compares identity for
        // exactly that reason.
        return new readonly class ($permissions) implements DeclaresPermissions {
            /**
             * @param list<Permission> $permissions
             */
            public function __construct(private array $permissions) {}

            public function permissions(): array
            {
                return $this->permissions;
            }
        };
    }
}
