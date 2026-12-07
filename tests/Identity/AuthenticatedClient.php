<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Identity;

use Ajajaj\Authorization\Permission\Permission;
use Ajajaj\Identity\Entity\Role;
use Ajajaj\Identity\Entity\User;
use Ajajaj\Identity\Token\JwtAccessTokens;
use Ajajaj\Tests\FixedClock;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\MockClock;

/**
 * Builds an account holding exactly the permissions a test names, and the header that
 * authenticates as it.
 *
 * Shared because every write test now needs one, and because the interesting assertions are
 * about *which* permissions an account holds — a helper that always granted `*:*` would make
 * the 403 cases impossible to write, which are the ones proving an endpoint names a permission
 * rather than a role.
 */
readonly class AuthenticatedClient
{
    public const string PASSWORD = 'correct horse battery staple';

    /**
     * @param list<string> $permissionNames
     *
     * @return array{HTTP_AUTHORIZATION: string} ready to pass as a request's `server` argument
     */
    public static function holding(
        KernelBrowser $client,
        array $permissionNames,
        string $email = 'admin@example.test',
        bool $active = true,
    ): array {
        $user = self::account($client, $permissionNames, $email, $active);

        return self::bearer($client->getContainer()->get('test.ajajaj.identity.access_tokens')->issue($user)->token);
    }

    /**
     * An account whose password is {@see PASSWORD}, for a test that logs in itself.
     *
     * @param list<string> $permissionNames
     */
    public static function account(
        KernelBrowser $client,
        array $permissionNames,
        string $email = 'admin@example.test',
        bool $active = true,
    ): User {
        $container = $client->getContainer();
        $entityManager = $container->get('test.doctrine.orm.default_entity_manager');
        $hasher = $container->get('test.security.user_password_hasher');

        $now = FixedClock::instant();

        $role = new Role(
            'test-role-' . \substr(\hash('xxh128', $email . \implode(',', $permissionNames)), 0, 8),
            \array_map(Permission::fromName(...), $permissionNames),
            $now,
        );
        $entityManager->persist($role);

        $user = new User($email, '', $now, $active);
        $user->setPassword($hasher->hashPassword($user, self::PASSWORD));
        $entityManager->persist($user);
        $entityManager->persist($user->assign($role, $now));

        $entityManager->flush();

        return $user;
    }

    /**
     * An access token signed with the application's keys and lifetime, as if issued at
     * `$issuedAt`, so a test can hold one that has already expired.
     *
     * @return array{HTTP_AUTHORIZATION: string}
     */
    public static function issuedAt(KernelBrowser $client, User $user, \DateTimeImmutable $issuedAt): array
    {
        $container = $client->getContainer();
        $accessTokens = new JwtAccessTokens(
            $container->get('test.lexik_jwt_authentication.key_loader'),
            $container->getParameter('lexik_jwt_authentication.encoder.signature_algorithm'),
            new MockClock($issuedAt),
            $container->getParameter('ajajaj.identity.access_token.lifetime_seconds'),
            0,
        );

        return self::bearer($accessTokens->issue($user)->token);
    }

    /**
     * @return array{HTTP_AUTHORIZATION: string}
     */
    public static function bearer(string $accessToken): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer ' . $accessToken];
    }

    /**
     * The common case: an account that may write to the catalogue.
     *
     * @return array{HTTP_AUTHORIZATION: string}
     */
    public static function writingProducts(KernelBrowser $client): array
    {
        return self::holding($client, ['catalogue.product:write']);
    }

    /**
     * Deactivates an account after its credential was issued.
     *
     * Exists so a test can assert the property that distinguishes this design from one reading
     * roles out of a token: revocation takes effect on the next request rather than when the
     * credential expires.
     */
    public static function deactivate(KernelBrowser $client, string $email): void
    {
        $entityManager = $client->getContainer()->get('test.doctrine.orm.default_entity_manager');

        $user = $entityManager->getRepository(User::class)->findOneBy(['email' => $email]);
        \assert($user instanceof User);

        $user->deactivate();
        $entityManager->flush();
    }

    /**
     * Takes every role away from an account, leaving the account itself active.
     */
    public static function revokeRoles(KernelBrowser $client, string $email): void
    {
        $entityManager = $client->getContainer()->get('test.doctrine.orm.default_entity_manager');

        $user = $entityManager->getRepository(User::class)->findOneBy(['email' => $email]);
        \assert($user instanceof User);

        foreach ($user->getRoleAssignments()->toArray() as $assignment) {
            $user->getRoleAssignments()->removeElement($assignment);
        }

        $entityManager->flush();
    }
}
