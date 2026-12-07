<?php

declare(strict_types=1);

namespace Ajajaj\Identity;

use Ajajaj\Identity\Entity\AdminUser;
use Ajajaj\Identity\Entity\Role;
use Ajajaj\Identity\Entity\User;
use Ajajaj\Identity\Exceptions\RoleNotFound;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Creates an administrator: the credential, the profile and the role grant.
 *
 * Separate from the console command that calls it, so creating an administrator is a thing the
 * application can do rather than a thing a command does. The bulk import and an eventual admin
 * API need the same three objects created together, and a second implementation of that would
 * drift — a missing role grant, an unhashed password — in ways that only show up as an account
 * behaving unlike the others.
 *
 * The three objects are created together because an administrator is not any one of them: a
 * `User` with no role grant authenticates and may do nothing. Creating them separately is how a
 * bootstrapping step half-succeeds.
 */
readonly class AdminUserFactory
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserPasswordHasherInterface $passwordHasher,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws RoleNotFound when no role carries that name
     */
    public function create(string $email, string $plainPassword, string $displayName, string $roleName): User
    {
        $role = $this->entityManager->getRepository(Role::class)->findOneBy(['name' => $roleName]);

        if (!$role instanceof Role) {
            throw new RoleNotFound($roleName);
        }

        $now = $this->clock->now();

        // The password is hashed against a User that exists but holds a placeholder, because
        // the hasher takes the user (it may salt from it) and the constructor requires the
        // hash. The placeholder never survives this method.
        $user = new User($email, '', $now);
        $user->setPassword($this->passwordHasher->hashPassword($user, $plainPassword));

        $this->entityManager->persist($user);
        $this->entityManager->persist(new AdminUser($user, $displayName, $now));
        $this->entityManager->persist($user->assign($role, $now));

        return $user;
    }

    public function accountExists(string $email): bool
    {
        return $this->entityManager->getRepository(User::class)->findOneBy(['email' => $email]) !== null;
    }
}
