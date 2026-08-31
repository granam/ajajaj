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
        $this->expectExceptionMessageMatches('/would then check would not be the ones/');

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
