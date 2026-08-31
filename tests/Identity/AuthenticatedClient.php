<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Identity;

use Ajajaj\Authorization\Permission\Permission;
use Ajajaj\Identity\Entity\Role;
use Ajajaj\Identity\Entity\User;
use Ajajaj\Identity\Entity\UserApiToken;
use Ajajaj\Tests\FixedClock;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Builds an account holding exactly the permissions a test names, and the header that
 * authenticates as it.
 *
 * Shared because every write test now needs one, and because the interesting assertions are
 * about *which* permissions an account holds — a helper that always granted `*:*` would make
 * the 403 cases impossible to write, which are the ones proving an endpoint names a permission
 * rather than a role.
 */
final readonly class AuthenticatedClient
{
    /**
     * @param list<string> $permissionNames
     *
     * @return array{HTTP_AUTHORIZATION: string} ready to pass as a request's `server` argument
     */
    public static function holding(
        KernelBrowser $client,
        array $permissionNames,
        string $email = 'admin@example.test',
        ?\DateTimeImmutable $tokenExpiresAt = null,
        bool $active = true,
    ): array {
        $container = $client->getContainer();

        // Fetched by the test-only public aliases rather than by class name: the real
        // services are private, and phpstan-symfony resolves both ids to their classes, so
        // no narrowing assert is needed — one would be a claim the analyser has already proved.
        $entityManager = $container->get('test.ajajaj.identity.entity_manager');
        $tokens = $container->get('test.ajajaj.identity.api_tokens');

        $now = FixedClock::instant();

        $role = new Role(
            'test-role-' . \substr(\hash('xxh128', $email . \implode(',', $permissionNames)), 0, 8),
            \array_map(static fn(string $name): Permission => Permission::fromName($name), $permissionNames),
            $now,
        );
        $entityManager->persist($role);

        $user = new User($email, 'not-used-by-token-authentication', $now, $active);
        $entityManager->persist($user);
        $entityManager->persist($user->assign($role, $now));

        $issued = $tokens->issue();
        $entityManager->persist(new UserApiToken($user, $issued['hash'], 'test', $now, $tokenExpiresAt));

        $entityManager->flush();

        return ['HTTP_AUTHORIZATION' => 'Bearer ' . $issued['token']];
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
        $entityManager = $client->getContainer()->get('test.ajajaj.identity.entity_manager');

        $user = $entityManager->getRepository(User::class)->findOneBy(['email' => $email]);
        \assert($user instanceof User);

        $user->deactivate();
        $entityManager->flush();
    }
}
