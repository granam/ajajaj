<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Entity;

use Ajajaj\Doctrine\IdentifiableEntity;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * That one user holds one role — and, when scoped, holds it only somewhere.
 *
 * **An entity rather than a plain many-to-many join table, and that is the point.** Scope
 * belongs to the *assignment*, not to the permission: "manage products, in the Polish store"
 * is a row, not a code change. Three of the surveyed cores arrived at that independently —
 * Vendure `Role ↔ Channel`, Saleor `Group.channels`, Spree `RoleUser.store_id` — which is the
 * strongest signal in the survey (docs/auth.md).
 *
 * A join table cannot carry the column, so modelling it as one would mean retrofitting the
 * scope later, across every grant that already exists. That retrofit is the expensive change
 * this design exists to avoid, which is why the dimension is here from the first migration
 * even though nothing reads it yet.
 *
 * **Null means unrestricted**, and it is the only value today: there is one shop. When there
 * are several, a scoped assignment names one and an unscoped one keeps meaning "everywhere",
 * so existing rows stay correct without being rewritten.
 */
#[ORM\Entity]
#[ORM\Table(name: 'role_assignment')]
#[ORM\UniqueConstraint(name: 'uniq_role_assignment_user_role_scope', columns: ['user_id', 'role_id', 'scope'])]
// Mirrors the index, so granting the same role twice reaches an admin as a message rather
// than as a driver exception. Note PostgreSQL treats NULLs as distinct in a unique index, so
// the database does not enforce the unscoped case at all — assign() is what keeps that one
// single, and this validator reports the scoped duplicates the index does catch.
#[UniqueEntity(
    fields: ['user', 'role', 'scope'],
    message: 'This role is already assigned to this user for that scope.',
    errorPath: 'role',
)]
class RoleAssignment
{
    use IdentifiableEntity;

    #[ORM\ManyToOne(targetEntity: User::class, inversedBy: 'roleAssignments')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    // No cascade delete on the role: removing a role that people still hold should fail
    // rather than silently strip their grants, so the constraint refuses and whoever meant
    // to remove it revokes the assignments first, deliberately.
    #[ORM\ManyToOne(targetEntity: Role::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Role $role;

    /**
     * Where this grant applies — a store, a channel, a warehouse. Null is unrestricted.
     *
     * A single string rather than a relation, because what a scope *is* has not been decided
     * yet: the shop is one today, and naming the target entity now would be inventing the
     * multi-store model as a side effect of the auth model. A string carries the dimension
     * without deciding its shape.
     */
    #[ORM\Column(length: 64, nullable: true)]
    #[Assert\Length(max: 64)]
    private ?string $scope;

    public function __construct(User $user, Role $role, \DateTimeImmutable $createdAt, ?string $scope = null)
    {
        $this->user = $user;
        $this->role = $role;
        $this->createdAt($createdAt);
        $this->scope = $scope;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getRole(): Role
    {
        return $this->role;
    }

    public function getScope(): ?string
    {
        return $this->scope;
    }
}
