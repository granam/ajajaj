<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Entity;

use Ajajaj\Doctrine\IdentifiableEntity;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Credentials, and the only thing in this application that authenticates.
 *
 * Vendure's shape: one credential entity, with {@see AdminUser} and {@see Customer} as
 * separate profiles hanging off it. One authentication path and one place to revoke, while
 * an admin and a shopper stay different things in the type system (docs/auth.md).
 *
 * **Not one shared table with an `is_staff` flag.** Saleor does that and now needs a query
 * whose only purpose is to undo the conflation; WooCommerce has the same problem with a
 * worse blast radius, since customer rows sit beside site administrators.
 *
 * **Not two credential entities either** (Sylius, Shopware), which duplicates password
 * reset, lockout and token issuance twice and lets the two implementations drift.
 *
 * What this class deliberately does not hold is *what someone may do*. That is the union of
 * its role assignments, resolved per request through the authorization module, so revoking
 * a role takes effect immediately rather than when a token expires — Medusa reads roles
 * from the JWT and cannot do that.
 */
#[ORM\Entity]
#[ORM\Table(name: 'app_user')]
// Validated in PHP as well as by the index: a duplicate registration must reach a client as
// a named field it can act on, not as SQLSTATE[23505] surfacing through the API as a 500.
#[UniqueEntity(fields: ['email'], message: 'An account with e-mail {{ value }} already exists.')]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    use IdentifiableEntity;

    /**
     * The login identifier. Stored as given rather than lower-cased: the local part of an
     * address is case-sensitive per RFC 5321, and folding it here would silently merge two
     * addresses a mail server treats as different. Matching is the authenticator's problem.
     */
    #[ORM\Column(length: 180, unique: true)]
    #[Assert\NotBlank(message: 'An account needs an e-mail address.')]
    #[Assert\Email(message: '{{ value }} is not a valid e-mail address.')]
    #[Assert\Length(max: 180)]
    private string $email;

    /**
     * The hash, never the password. Length allows for bcrypt, argon2id and whatever
     * `password_hashers: auto` picks next — a column sized to today's algorithm is a
     * migration the first time that changes.
     */
    #[ORM\Column(length: 255)]
    private string $password;

    /**
     * Whether this account may authenticate at all.
     *
     * Separate from deleting the row, because an account that placed orders cannot be
     * deleted without taking its history with it. Checked by the authenticator, so a
     * deactivated user's existing credential stops working immediately.
     */
    #[ORM\Column(name: 'is_active', options: ['default' => true])]
    private bool $active;

    /**
     * @var Collection<int, RoleAssignment>
     */
    #[ORM\OneToMany(
        targetEntity: RoleAssignment::class,
        mappedBy: 'user',
        cascade: ['persist', 'remove'],
        orphanRemoval: true,
    )]
    private Collection $roleAssignments;

    public function __construct(string $email, string $password, \DateTimeImmutable $createdAt, bool $active = true)
    {
        $this->email = $email;
        $this->password = $password;
        $this->createdAt($createdAt);
        $this->active = $active;
        $this->roleAssignments = new ArrayCollection();
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    public function setPassword(string $hashedPassword): void
    {
        $this->password = $hashedPassword;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function deactivate(): void
    {
        $this->active = false;
    }

    public function getUserIdentifier(): string
    {
        // Asserted rather than merely declared: UserInterface promises a non-empty identifier,
        // and an empty e-mail would make the security component look up "" as a user. The
        // NotBlank above is what normally prevents it, but validation runs on the write path
        // and this is read on every authenticated request, so the guarantee is restated where
        // it is relied on. assert() is live in dev and test (CLAUDE.md), so this is an
        // executable claim rather than an annotation.
        \assert($this->email !== '');

        return $this->email;
    }

    /**
     * Symfony's roles-only model, deliberately answered with the minimum.
     *
     * This is *not* where authorization lives. Symfony's `is_granted()` takes an attribute
     * string and has no permission or scope concept, so everything this project decides sits
     * on top of it, in PermissionListener — and an endpoint names a permission, never a role
     * (docs/auth.md). Returning the application's real roles here would publish a second
     * vocabulary that looks authoritative and is not: someone would write
     * `is_granted('ROLE_ADMIN')`, and that is the outcome docs/auth.md describes and this
     * design exists to avoid.
     *
     * `ROLE_USER` is returned because Symfony treats an empty role list as unauthenticated.
     *
     * @return list<string>
     */
    public function getRoles(): array
    {
        return ['ROLE_USER'];
    }

    /**
     * @return Collection<int, RoleAssignment>
     */
    public function getRoleAssignments(): Collection
    {
        return $this->roleAssignments;
    }

    public function assign(Role $role, \DateTimeImmutable $assignedAt, ?string $scope = null): RoleAssignment
    {
        foreach ($this->roleAssignments as $existing) {
            if ($existing->getRole() === $role && $existing->getScope() === $scope) {
                return $existing;
            }
        }

        $assignment = new RoleAssignment($this, $role, $assignedAt, $scope);
        $this->roleAssignments->add($assignment);

        return $assignment;
    }

    /**
     * Required by UserInterface. Nothing to erase: the plaintext password never reaches a
     * property, so there is no transient credential to clear after authentication.
     */
    public function eraseCredentials(): void {}
}
