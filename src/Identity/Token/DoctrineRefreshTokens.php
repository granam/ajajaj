<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Token;

use Ajajaj\Identity\Entity\RefreshToken;
use Ajajaj\Identity\Entity\User;
use Ajajaj\Identity\Token\Exceptions\RefreshTokenRejected;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

readonly class DoctrineRefreshTokens implements RefreshTokens
{
    private const string REUSED = 'reused';

    private const string INACTIVE = 'inactive';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private OpaqueTokens $tokens,
        private ClockInterface $clock,
        private int $lifetimeSeconds,
    ) {}

    public function issue(User $user): IssuedToken
    {
        // Random rather than v7, which would read the wall clock behind the application's back.
        return $this->issueInFamily($user, Uuid::v4()->toRfc4122(), $this->clock->now())[1];
    }

    public function rotate(string $presented, \Closure $issueAccessToken): RotatedRefreshToken
    {
        $stored = $this->entityManager
            ->getRepository(RefreshToken::class)
            ->findOneBy(['tokenHash' => $this->tokens->hash($presented)]);

        if (!$stored instanceof RefreshToken) {
            throw new RefreshTokenRejected('This refresh token identifies nobody.');
        }

        // A replay is a replay at any age and for any account, so it is caught before both.
        if ($stored->getUsedAt() !== null) {
            $this->refuseReplay($stored);
        }

        $now = $this->clock->now();

        if ($stored->isExpiredAt($now)) {
            throw new RefreshTokenRejected('This refresh token has expired.');
        }

        $user = $stored->getUser();

        $written = null;

        // The successor is written in the transaction that spends its parent: a concurrent reuse
        // waits on the spent row's lock, so its DELETE of the family sees the successor too.
        try {
            $outcome = $this->entityManager->getConnection()->transactional(
                function () use ($stored, $user, $now, $issueAccessToken, &$written): RotatedRefreshToken|string {
                    if (!$this->spend($stored, $now)) {
                        return self::REUSED;
                    }

                    if (!$user->isActive()) {
                        return self::INACTIVE;
                    }

                    [$written, $successor] = $this->issueInFamily($user, $stored->getFamily(), $now);
                    $this->entityManager->flush();

                    return new RotatedRefreshToken($user, $successor, $issueAccessToken($user));
                },
            );
        } catch (\Throwable $failure) {
            // Rolled back in the database; the unit of work must not go on managing the row.
            if ($written !== null) {
                $this->entityManager->detach($written);
            }

            throw $failure;
        }

        if ($outcome === self::REUSED) {
            $this->refuseReplay($stored);
        }

        if ($outcome === self::INACTIVE) {
            throw new RefreshTokenRejected('This account is not active.');
        }

        return $outcome;
    }

    /**
     * Spent before, so two parties hold it and this one cannot be told from the thief: both
     * lose the chain, and the owner logs in again.
     */
    private function refuseReplay(RefreshToken $stored): never
    {
        $this->revokeFamily($stored->getFamily());

        throw new RefreshTokenRejected('This refresh token was already used; its whole chain is revoked.');
    }

    /**
     * @return array{RefreshToken, IssuedToken}
     */
    private function issueInFamily(User $user, string $family, \DateTimeImmutable $now): array
    {
        $issued = $this->tokens->issue();
        $expiresAt = $now->modify(\sprintf('+%d seconds', $this->lifetimeSeconds));
        $stored = new RefreshToken($user, $issued['hash'], $family, $now, $expiresAt);

        $this->entityManager->persist($stored);

        return [$stored, new IssuedToken($issued['token'], $expiresAt, $this->lifetimeSeconds)];
    }

    /**
     * One conditional UPDATE, so two refreshes racing on the same token cannot both win: the
     * loser sees no row changed and is treated as the replay it is.
     */
    private function spend(RefreshToken $token, \DateTimeImmutable $now): bool
    {
        $changed = $this->entityManager->createQueryBuilder()
            ->update(RefreshToken::class, 'token')
            ->set('token.usedAt', ':now')
            ->where('token.id = :id')
            ->andWhere('token.usedAt IS NULL')
            ->setParameter('now', $now, 'datetime_immutable')
            ->setParameter('id', $token->getId(), 'uuid')
            ->getQuery()
            ->execute();

        return $changed === 1;
    }

    /**
     * Repeated until nothing is left: a refresh committing while one pass waits on its row adds
     * a successor that pass's snapshot cannot see.
     */
    private function revokeFamily(string $family): void
    {
        $revocation = $this->entityManager->createQueryBuilder()
            ->delete(RefreshToken::class, 'token')
            ->where('token.family = :family')
            ->setParameter('family', $family)
            ->getQuery();

        do {
            $deleted = $revocation->execute();
        } while ($deleted !== 0);
    }
}
