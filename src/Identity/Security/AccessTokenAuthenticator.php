<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Security;

use Ajajaj\Exceptions\AuthenticationRequired;
use Ajajaj\Identity\Entity\User;
use Ajajaj\Identity\Token\AccessTokens;
use Ajajaj\Identity\Token\Exceptions\AccessTokenRejected;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

/**
 * Authenticates `Authorization: Bearer <access token>`.
 *
 * Every failure answers the same problem, so a forged token, an expired one and a deactivated
 * account cannot be told apart. The user is loaded on every request, which is what makes
 * deactivation take effect before the token expires.
 */
class AccessTokenAuthenticator extends AbstractAuthenticator
{
    private const string SCHEME = 'Bearer ';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AccessTokens $accessTokens,
    ) {}

    /**
     * False, never null: Symfony reads null as "authenticate lazily", which would run this on
     * every anonymous read and 401 the public catalogue.
     */
    public function supports(Request $request): bool
    {
        return \str_starts_with((string) $request->headers->get('Authorization', ''), self::SCHEME);
    }

    public function authenticate(Request $request): Passport
    {
        $header = (string) $request->headers->get('Authorization', '');
        $token = \substr($header, \strlen(self::SCHEME));

        if ($token === '') {
            throw new CustomUserMessageAuthenticationException('The Authorization header carries no token.');
        }

        $user = $this->userHolding($token);

        return new SelfValidatingPassport(new UserBadge(
            $user->getUserIdentifier(),
            static fn(): User => $user,
        ));
    }

    /**
     * @throws AuthenticationException
     */
    private function userHolding(string $token): User
    {
        try {
            $userId = $this->accessTokens->userIdIn($token);
        } catch (AccessTokenRejected $rejected) {
            throw new CustomUserMessageAuthenticationException($rejected->getMessage(), previous: $rejected);
        }

        $user = $this->entityManager->find(User::class, $userId);

        if (!$user instanceof User) {
            throw new CustomUserMessageAuthenticationException('This token identifies nobody.');
        }

        if (!$user->isActive()) {
            throw new CustomUserMessageAuthenticationException('This account is not active.');
        }

        return $user;
    }

    public function onAuthenticationSuccess(Request $request, mixed $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        // Thrown rather than rendered here, so the body comes from the one renderer every
        // other error goes through.
        throw new AuthenticationRequired(previous: $exception);
    }
}
