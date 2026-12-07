<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Api;

use Ajajaj\Api\MergePatch\MergePatchDocument;
use Ajajaj\Api\MergePatch\MergePatchReader;
use Ajajaj\Api\Problem\ViolationPointer;
use Ajajaj\Exceptions\RequestFieldInvalid;
use Ajajaj\Exceptions\RequestHasSeveralProblems;
use Ajajaj\Identity\Api\Exceptions\CredentialsRejected;
use Ajajaj\Identity\Entity\User;
use Ajajaj\Identity\Token\AccessTokens;
use Ajajaj\Identity\Token\Exceptions\RefreshTokenRejected;
use Ajajaj\Identity\Token\IssuedToken;
use Ajajaj\Identity\Token\RefreshTokens;
use ApiPlatform\Metadata\Operation as OperationMetadata;
use ApiPlatform\State\ProcessorInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

/**
 * Logs in with a password, or renews with a refresh token, and answers with a token pair.
 *
 * @implements ProcessorInterface<mixed, AccessTokenResource>
 */
readonly class AccessTokenProcessor implements ProcessorInterface
{
    private const array MEDIA_TYPES = ['application/vnd.ajajaj.v1+json', 'application/json'];

    public function __construct(
        private MergePatchReader $bodyReader,
        private RequestStack $requestStack,
        private EntityManagerInterface $entityManager,
        private UserPasswordHasherInterface $passwordHasher,
        private PasswordHasherFactoryInterface $passwordHasherFactory,
        private AccessTokens $accessTokens,
        private RefreshTokens $refreshTokens,
    ) {}

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    public function process(
        mixed $data,
        OperationMetadata $operation,
        array $uriVariables = [],
        array $context = [],
    ): AccessTokenResource {
        $request = $this->requestStack->getCurrentRequest()
            ?? throw new \LogicException('A token request needs a request to read its body from.');

        $body = $this->bodyReader->read($request, self::MEDIA_TYPES);

        return $operation->getName() === AccessTokenResource::REFRESH_OPERATION
            ? $this->refreshed($body)
            : $this->loggedIn($body);
    }

    private function loggedIn(MergePatchDocument $body): AccessTokenResource
    {
        $members = $this->stringMembers($body, ['email', 'password']);

        // Refused before the lookup: a hasher rejects these without hashing, which an unknown
        // e-mail could not imitate, so the answer or its timing would tell the two apart.
        if ($members['password'] === '' || \strlen($members['password']) > PasswordHasherInterface::MAX_PASSWORD_LENGTH) {
            throw new CredentialsRejected();
        }

        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => $members['email']]);

        if (!$user instanceof User) {
            // Pays for a hash anyway, so the response time does not tell which e-mails have accounts.
            $this->passwordHasherFactory->getPasswordHasher(User::class)->hash($members['password']);

            throw new CredentialsRejected();
        }

        // The hash first although it is the costly half: a deactivated account must take as
        // long to refuse as a wrong password, or the timing tells them apart.
        if (!$this->passwordHasher->isPasswordValid($user, $members['password']) || !$user->isActive()) {
            throw new CredentialsRejected();
        }

        // `password_hashers: auto` promises a stronger hash once PHP offers one; this is the
        // only moment the plain password is at hand to produce it.
        if ($this->passwordHasher->needsRehash($user)) {
            $user->setPassword($this->passwordHasher->hashPassword($user, $members['password']));
        }

        $accessToken = $this->accessTokens->issue($user);
        $refreshToken = $this->refreshTokens->issue($user);
        $this->entityManager->flush();

        return $this->tokenPair($accessToken, $refreshToken);
    }

    private function refreshed(MergePatchDocument $body): AccessTokenResource
    {
        $members = $this->stringMembers($body, ['refreshToken']);

        try {
            $rotated = $this->refreshTokens->rotate($members['refreshToken'], $this->accessTokens->issue(...));
        } catch (RefreshTokenRejected $rejected) {
            throw new CredentialsRejected(previous: $rejected);
        }

        return $this->tokenPair($rotated->accessToken, $rotated->successor);
    }

    private function tokenPair(IssuedToken $accessToken, IssuedToken $refreshToken): AccessTokenResource
    {
        return new AccessTokenResource(
            accessToken: $accessToken->token,
            tokenType: 'Bearer',
            expiresIn: $accessToken->lifetimeSeconds,
            refreshToken: $refreshToken->token,
            refreshTokenExpiresIn: $refreshToken->lifetimeSeconds,
        );
    }

    /**
     * The members named, each a string, and no other.
     *
     * No value sent here is echoed into a problem, only its type: a password typed under a
     * misspelt name is still a password, and a problem body gets logged.
     *
     * @param non-empty-list<string> $names
     *
     * @return array<string, string>
     */
    private function stringMembers(MergePatchDocument $body, array $names): array
    {
        $problems = [];

        foreach ($body->namedMembers() as $member) {
            if (!\in_array($member, $names, true)) {
                $problems[] = new RequestFieldInvalid(
                    ViolationPointer::fromMemberName($member),
                    \get_debug_type($body->value($member)),
                    \sprintf('This request has no member "%s". Known members: %s.', $member, \implode(', ', $names)),
                );
            }
        }

        $values = [];

        foreach ($names as $name) {
            $value = $body->value($name);

            if (\is_string($value)) {
                $values[$name] = $value;

                continue;
            }

            $problems[] = new RequestFieldInvalid(
                ViolationPointer::fromMemberName($name),
                $body->names($name) ? \get_debug_type($value) : null,
                \sprintf('%s is required, as a string.', $name),
            );
        }

        if ($problems !== []) {
            throw \count($problems) === 1 ? $problems[0] : new RequestHasSeveralProblems($problems);
        }

        return $values;
    }
}
