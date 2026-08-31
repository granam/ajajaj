<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Security;

use Ajajaj\Identity\Api\Exception\AuthenticationRequired;
use Ajajaj\Identity\Entity\User;
use Ajajaj\Identity\Entity\UserApiToken;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

/**
 * Authenticates `Authorization: Bearer <token>` against the stored token hashes.
 *
 * **`supports()` returns false, not null, when no credential is present**, and the difference
 * is what keeps the public catalogue public. Symfony reads `null` as *lazy* — "authenticate
 * this request when someone asks who the user is" — so a request with no Authorization header
 * still reaches `authenticate()`, which throws, and the entry point answers 401 to an
 * anonymous `GET /products`. `false` means this authenticator does not apply, leaving the
 * request unauthenticated and letting the operation decide: reads require nothing, and only an
 * operation declaring a permission refuses.
 *
 * Verified against AuthenticatorManager::supports(), which folds `null` into a `$lazy` flag
 * rather than skipping the authenticator.
 *
 * Every failure answers the *same* problem, on purpose: a missing token, a malformed header, a
 * token nobody holds, an expired one and a deactivated account are indistinguishable to the
 * client. Saying which would let someone probe for valid tokens and for which accounts exist.
 *
 * Nothing is cached on this service. The kernel is resident under worker mode, so a property
 * holding the last resolved user is the next request's identity.
 */
final class ApiTokenAuthenticator extends AbstractAuthenticator
{
    private const string SCHEME = 'Bearer ';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ApiTokens $tokens,
        private readonly ClockInterface $clock,
    ) {}

    /**
     * The nullable return type is the interface's; this implementation never uses the null
     * arm, and the docblock says so rather than the signature, which cannot narrow it.
     */
    public function supports(Request $request): bool
    {
        // False, not null: null means "authenticate lazily" and would run this authenticator
        // on every anonymous read. See the class docblock.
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

        // SelfValidatingPassport because the credential was already proved by finding its
        // hash: there is no password to check afterwards, and adding a PasswordCredentials
        // badge would ask the hasher to verify something that is not a password.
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
        $stored = $this->entityManager
            ->getRepository(UserApiToken::class)
            ->findOneBy(['tokenHash' => $this->tokens->hash($token)]);

        if (!$stored instanceof UserApiToken) {
            throw new CustomUserMessageAuthenticationException('This token identifies nobody.');
        }

        if ($stored->isExpiredAt($this->clock->now())) {
            throw new CustomUserMessageAuthenticationException('This token has expired.');
        }

        $user = $stored->getUser();

        // Checked at authentication rather than by deleting tokens on deactivation, so a
        // deactivated account stops working immediately even for credentials issued before
        // it was deactivated — including ones issued by another administrator.
        if (!$user->isActive()) {
            throw new CustomUserMessageAuthenticationException('This account is not active.');
        }

        return $user;
    }

    public function onAuthenticationSuccess(Request $request, mixed $token, string $firewallName): ?Response
    {
        // Null lets the request continue to the controller, which is the whole point of
        // authenticating: this authenticator answers no requests of its own.
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        // Thrown rather than rendered here, so the body is built by the one renderer every
        // other error goes through — this API has one error shape, and a Response built here
        // would be a second one that drifts from the published schema.
        throw new AuthenticationRequired(previous: $exception);
    }
}
