<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Authorization;

use Ajajaj\Authorization\Permission\DeclaresPermissions;
use Ajajaj\Authorization\Permission\DuplicatePermission;
use Ajajaj\Authorization\Permission\PermissionVocabularyPass;
use Ajajaj\Tests\Authorization\Fixture\PluginPermissions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * That a collision stops the *build* rather than a request.
 *
 * PermissionVocabularyTest proves the vocabulary refuses a duplicate when it is constructed;
 * this proves the construction actually happens while the container compiles. They are
 * different claims, and only this one is the issue's requirement — a registry that detected
 * the duplicate lazily would satisfy the first test and still let the collision reach
 * production, where the question being asked is whether someone may write to the catalogue.
 *
 * The guard branches are tested here too. Each exists because a tagged service this pass
 * cannot construct must fail rather than be skipped: skipping drops it from the collision
 * check while leaving it live, which produces exactly the runtime duplicate the pass exists
 * to prevent — and produces it silently.
 *
 * One guard is deliberately not exercised: the tagged *alias*. `findTaggedServiceIds()`
 * iterates definitions only, so an alias can never be returned by it and the branch is
 * unreachable through this entry point. It is kept because the pass it mirrors keeps it and
 * because reachability is a fact about today's Symfony rather than about the rule, but a
 * test would have to fake a container shape the framework does not produce — which tests
 * the fake, not the pass.
 */
final class CollisionFailsTheBuildTest extends TestCase
{
    #[Test]
    public function two_modules_declaring_one_name_stop_the_container_from_compiling(): void
    {
        $container = self::containerDeclaring([
            'ajajaj.test.first' => PluginPermissions::class,
            'ajajaj.test.second' => SecondPluginPermissions::class,
        ]);

        $this->expectException(DuplicatePermission::class);
        $this->expectExceptionMessageMatches('/wishlist\.wishlist:read/');

        new PermissionVocabularyPass()->process($container);
    }

    #[Test]
    public function one_declaration_compiles(): void
    {
        $container = self::containerDeclaring(['ajajaj.test.only' => PluginPermissions::class]);

        new PermissionVocabularyPass()->process($container);

        self::addToAssertionCount(1);
    }

    #[Test]
    public function a_declaration_needing_constructor_arguments_fails(): void
    {
        $container = self::containerDeclaring(['ajajaj.test.needy' => NeedyPermissions::class]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/constructor argument/');

        new PermissionVocabularyPass()->process($container);
    }

    #[Test]
    public function a_declaration_configured_with_arguments_fails_rather_than_being_built_with_defaults(): void
    {
        $container = new ContainerBuilder();
        $definition = new Definition(OptionalPermissions::class);
        $definition->setArguments(['wishlist']);
        $definition->addTag(PermissionVocabularyPass::TAG);
        $container->setDefinition('ajajaj.test.configured', $definition);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/passes constructor arguments/');

        new PermissionVocabularyPass()->process($container);
    }

    /**
     * The guard's realistic hole, and the reason it lists ways to diverge rather than
     * checking constructor arguments alone: `calls:` on a declaration with an optional
     * constructor argument reports no arguments, so a check on those alone lets it through —
     * and the pass then verifies `fallback.thing:*` while the container serves
     * `catalogue.thing:*`. A collision between the names that actually exist would go
     * unnoticed, which is precisely what this pass is for.
     */
    #[Test]
    public function a_declaration_configured_by_setter_injection_fails(): void
    {
        $container = new ContainerBuilder();
        $definition = new Definition(SettablePermissions::class);
        $definition->addMethodCall('setModule', ['catalogue']);
        $definition->addTag(PermissionVocabularyPass::TAG);
        $container->setDefinition('ajajaj.test.setter', $definition);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/configures method calls/');

        new PermissionVocabularyPass()->process($container);
    }

    #[Test]
    public function a_declaration_built_by_a_factory_fails(): void
    {
        $container = new ContainerBuilder();
        $definition = new Definition(SettablePermissions::class);
        $definition->setFactory([PermissionsFactory::class, 'create']);
        $definition->addTag(PermissionVocabularyPass::TAG);
        $container->setDefinition('ajajaj.test.factory', $definition);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/built by a factory/');

        new PermissionVocabularyPass()->process($container);
    }

    /**
     * A synthetic definition is never built from its class at all, so checking one invents
     * names no runtime service has — a collision the pass could report against a service
     * that does not exist, or miss for one that does.
     */
    #[Test]
    public function a_synthetic_declaration_fails(): void
    {
        $container = new ContainerBuilder();
        $definition = new Definition(SettablePermissions::class);
        $definition->setSynthetic(true);
        $definition->addTag(PermissionVocabularyPass::TAG);
        $container->setDefinition('ajajaj.test.synthetic', $definition);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/is synthetic/');

        new PermissionVocabularyPass()->process($container);
    }

    #[Test]
    public function a_tagged_service_not_implementing_the_interface_fails(): void
    {
        $container = self::containerDeclaring(['ajajaj.test.wrong' => \stdClass::class]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/does not implement/');

        new PermissionVocabularyPass()->process($container);
    }

    /**
     * @param array<string, class-string> $declarations
     */
    private static function containerDeclaring(array $declarations): ContainerBuilder
    {
        $container = new ContainerBuilder();

        foreach ($declarations as $serviceId => $class) {
            $definition = new Definition($class);
            $definition->addTag(PermissionVocabularyPass::TAG);
            $container->setDefinition($serviceId, $definition);
        }

        return $container;
    }
}

/**
 * A second module claiming the wishlist's names, so the collision is between two genuinely
 * different declaring classes rather than one class registered twice.
 */
final readonly class SecondPluginPermissions implements DeclaresPermissions
{
    public function permissions(): array
    {
        return new PluginPermissions()->permissions();
    }
}

final readonly class NeedyPermissions implements DeclaresPermissions
{
    public function __construct(private string $module) {}

    public function permissions(): array
    {
        return \Ajajaj\Authorization\Permission\CrudPermissions::for($this->module, 'thing');
    }
}

final readonly class OptionalPermissions implements DeclaresPermissions
{
    public function __construct(private string $module = 'fallback') {}

    public function permissions(): array
    {
        return \Ajajaj\Authorization\Permission\CrudPermissions::for($this->module, 'thing');
    }
}

/**
 * Configurable after construction, which is what makes the divergence visible: built by this
 * pass it declares `fallback.thing:*`, built by a container that calls `setModule()` it
 * declares something else.
 */
final class SettablePermissions implements DeclaresPermissions
{
    private string $module = 'fallback';

    public function setModule(string $module): void
    {
        $this->module = $module;
    }

    public function permissions(): array
    {
        return \Ajajaj\Authorization\Permission\CrudPermissions::for($this->module, 'thing');
    }
}

final readonly class PermissionsFactory
{
    public static function create(): DeclaresPermissions
    {
        $permissions = new SettablePermissions();
        $permissions->setModule('pricing');

        return $permissions;
    }
}
