<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Entity;

use Ajajaj\Authorization\Permission\Permission;
use Ajajaj\Doctrine\IdentifiableEntity;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A named bundle of permissions — **data, not code**.
 *
 * The line this whole design rests on: the permission vocabulary is generated in PHP and
 * cannot be added to at runtime, while which permissions a role holds is a row an admin
 * edits. Saleor pays a Django migration per permission and Shopware a backfill migration per
 * privilege; here composing a new role is an INSERT (docs/auth.md).
 *
 * Permissions are stored as **names**, not as a relation to a permission table. There is no
 * such table by design — the vocabulary lives in code, so a join table would be a second
 * copy of it that has to be kept in step by a migration, which is exactly what "permissions
 * are code" refuses.
 *
 * **A name is validated when written, never when read.** A vocabulary that shrank — a plugin
 * removed — must not make an existing role unloadable: the row is a fact about what someone
 * was granted, and a deployment should fail to *satisfy* a permission rather than fail to
 * read the role mentioning it. So `permissionNames()` returns strings and the checking
 * happens where a role is edited.
 */
#[ORM\Entity]
#[ORM\Table(name: 'role')]
#[UniqueEntity(fields: ['name'], message: 'A role named {{ value }} already exists.')]
class Role
{
    use IdentifiableEntity;

    /**
     * The handle a role is granted by — `super-admin`, `catalogue-editor`. Hyphenated
     * rather than the `ROLE_` Symfony convention, because these are not Symfony roles and
     * spelling them alike would invite someone to write `is_granted('super-admin')`.
     */
    #[ORM\Column(length: 64, unique: true)]
    #[Assert\NotBlank(message: 'A role needs a name.')]
    #[Assert\Length(max: 64)]
    #[Assert\Regex(
        pattern: '/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
        message: 'A role name may contain only lowercase letters, digits and hyphens.',
    )]
    private string $name;

    /**
     * Permission names this role holds, as written in the vocabulary.
     *
     * @var list<string>
     */
    #[ORM\Column(type: 'json')]
    private array $permissions;

    /**
     * @param list<Permission> $permissions
     */
    public function __construct(string $name, array $permissions, \DateTimeImmutable $createdAt)
    {
        $this->name = $name;
        $this->createdAt($createdAt);
        $this->permissions = self::namesOf($permissions);
    }

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * @return list<string>
     */
    public function permissionNames(): array
    {
        return $this->permissions;
    }

    /**
     * The permissions as objects, for the checker.
     *
     * A name the vocabulary no longer knows is still parsed here rather than dropped: it is
     * a well-formed permission that simply satisfies nothing today, and silently discarding
     * it would turn "the plugin is not installed" into "the grant never existed".
     *
     * @return list<Permission>
     */
    public function permissions(): array
    {
        return \array_map(
            static fn(string $name): Permission => Permission::fromName($name),
            $this->permissions,
        );
    }

    /**
     * @param list<Permission> $permissions
     */
    public function grant(array $permissions): void
    {
        $this->permissions = self::namesOf($permissions);
    }

    /**
     * @param list<Permission> $permissions
     *
     * @return list<string>
     */
    private static function namesOf(array $permissions): array
    {
        return \array_values(\array_unique(\array_map(
            static fn(Permission $permission): string => $permission->name(),
            $permissions,
        )));
    }
}
