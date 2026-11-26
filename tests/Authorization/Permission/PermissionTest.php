<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Authorization\Permission;

use Ajajaj\Authorization\Permission\Exceptions\PermissionNameMalformed;
use Ajajaj\Authorization\Permission\Permission;
use Ajajaj\Authorization\Permission\PermissionVerb;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The permission name and the rule that decides whether one satisfies another.
 *
 * The satisfaction tests carry the weight: they are the authorization decision itself, and
 * every one of them is a sentence about who may do what. A wrong answer here is not a bug
 * in a helper, it is someone editing a catalogue they should not reach.
 */
class PermissionTest extends TestCase
{
    #[Test]
    public function a_permission_names_its_module_resource_and_operation(): void
    {
        self::assertSame(
            'catalogue.product:write',
            Permission::of('catalogue', 'product', PermissionVerb::Write)->name(),
        );
    }

    #[Test]
    public function a_name_survives_a_round_trip(): void
    {
        foreach (['catalogue.product:read', 'pricing.price_list:delete', 'catalogue.product:*', '*:read', '*:*'] as $name) {
            self::assertSame($name, Permission::fromName($name)->name(), $name);
        }
    }

    /**
     * The wildcards, each of which is an ordinary permission rather than a branch in a
     * checker — the whole reason a merchant can grant and revoke one as a database row.
     */
    #[Test]
    public function everything_satisfies_every_permission(): void
    {
        $superAdmin = Permission::everything();

        foreach (['catalogue.product:write', 'pricing.price_list:delete', 'wishlist.wishlist:read'] as $required) {
            self::assertTrue(
                $superAdmin->satisfies(Permission::fromName($required)),
                \sprintf('*:* should satisfy %s', $required),
            );
        }
    }

    #[Test]
    public function everything_to_a_resource_satisfies_only_that_resource(): void
    {
        $allProducts = Permission::everythingTo('catalogue', 'product');

        self::assertTrue($allProducts->satisfies(Permission::fromName('catalogue.product:delete')));
        self::assertFalse($allProducts->satisfies(Permission::fromName('pricing.price_list:read')));
    }

    #[Test]
    public function one_verb_everywhere_satisfies_only_that_verb(): void
    {
        $reporting = Permission::everywhere(PermissionVerb::Read);

        self::assertTrue($reporting->satisfies(Permission::fromName('catalogue.product:read')));
        self::assertTrue($reporting->satisfies(Permission::fromName('pricing.price_list:read')));
        self::assertFalse($reporting->satisfies(Permission::fromName('catalogue.product:write')));
    }

    #[Test]
    public function an_exact_permission_satisfies_itself_and_nothing_else(): void
    {
        $write = Permission::fromName('catalogue.product:write');

        self::assertTrue($write->satisfies(Permission::fromName('catalogue.product:write')));
        self::assertFalse($write->satisfies(Permission::fromName('catalogue.product:read')));
        self::assertFalse($write->satisfies(Permission::fromName('catalogue.product:delete')));
    }

    /**
     * The direction that is easy to get backwards, and the one that would be a hole rather
     * than an inconvenience: a wildcard *held* widens what its holder may do, but a
     * wildcard *asked for* must not be answered by a narrow permission — otherwise anyone
     * holding `catalogue.product:read` could satisfy a requirement to do everything.
     */
    #[Test]
    public function a_narrow_permission_never_satisfies_a_wildcard_requirement(): void
    {
        $read = Permission::fromName('catalogue.product:read');

        self::assertFalse($read->satisfies(Permission::everything()));
        self::assertFalse($read->satisfies(Permission::everythingTo('catalogue', 'product')));
        self::assertFalse($read->satisfies(Permission::everywhere(PermissionVerb::Read)));
    }

    #[Test]
    #[DataProvider('malformedNames')]
    public function a_malformed_name_is_refused(string $name): void
    {
        $this->expectException(PermissionNameMalformed::class);

        Permission::fromName($name);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedNames(): iterable
    {
        yield 'no operation' => ['catalogue.product'];
        yield 'no module' => ['product:write'];
        yield 'unknown operation' => ['catalogue.product:publish'];
        yield 'operation misspelled' => ['catalogue.product:writ'];
        yield 'empty module' => ['.product:write'];
        yield 'empty resource' => ['catalogue.:write'];
        yield 'uppercase' => ['Catalogue.Product:write'];
        yield 'a separator inside a component' => ['catalogue.pro:duct:write'];
    }
}
