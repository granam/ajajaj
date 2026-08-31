<?php

declare(strict_types=1);

namespace Ajajaj\Identity;

use Ajajaj\Identity\Entity\AdminUser;
use Ajajaj\Identity\Entity\Role;
use Ajajaj\Identity\Entity\User;
use Ajajaj\Identity\Entity\UserApiToken;
use Ajajaj\Identity\Exception\RoleNotFound;
use Ajajaj\Identity\Security\ApiTokens;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Creates an administrator: the credential, the profile, the role grant and a first token.
 *
 * Separate from the console command that calls it, so creating an administrator is a thing the
 * application can do rather than a thing a command does. The bulk import and an eventual admin
 * API need the same four objects created together, and a second implementation of that would
 * drift — a missing role grant, an unhashed password — in ways that only show up as an account
 * behaving unlike the others.
 *
 * The four objects are created together because an administrator is not any one of them: a
 * `User` with no role grant authenticates and may do nothing, and a grant with no token cannot
 * be used at all. Creating them separately is how a bootstrapping step half-succeeds.
 */
final readonly class AdministratorFactory
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserPasswordHasherInterface $passwordHasher,
        private ApiTokens $tokens,
        private ClockInterface $clock,
    ) {}

    /**
     * @return array{user: User, token: string} the plaintext token is returned once and never recoverable
     *
     * @throws RoleNotFound when no role carries that name
     */
    public function create(string $email, string $plainPassword, string $displayName, string $roleName): array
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
        $user->changePassword($this->passwordHasher->hashPassword($user, $plainPassword));

        $issued = $this->tokens->issue();

        $this->entityManager->persist($user);
        $this->entityManager->persist(new AdminUser($user, $displayName, $now));
        $this->entityManager->persist($user->assign($role, $now));
        $this->entityManager->persist(new UserApiToken($user, $issued['hash'], 'created with the account', $now));

        return ['user' => $user, 'token' => $issued['token']];
    }

    public function accountExists(string $email): bool
    {
        return $this->entityManager->getRepository(User::class)->findOneBy(['email' => $email]) !== null;
    }
}
