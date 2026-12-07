<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Entity;

use Ajajaj\Doctrine\IdentifiableEntity;
use Doctrine\ORM\Mapping as ORM;

/**
 * One link in a chain of refresh tokens, each spent by the refresh that issues the next.
 *
 * Only the SHA-256 is stored, so a dump or a replica of this table hands over no session.
 * A spent link is kept until it expires: presenting it again means it was copied, and the
 * whole `family` is revoked (docs/implementation/authorization.md).
 */
#[ORM\Entity]
#[ORM\Table(name: 'refresh_token')]
#[ORM\UniqueConstraint(name: 'uniq_refresh_token_token_hash', columns: ['token_hash'])]
#[ORM\Index(name: 'idx_refresh_token_user', columns: ['user_id'])]
#[ORM\Index(name: 'idx_refresh_token_family', columns: ['family'])]
class RefreshToken
{
    use IdentifiableEntity;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(name: 'token_hash', length: 64)]
    private string $tokenHash;

    /**
     * Shared by every token descended from one login, so a replay can revoke them all.
     */
    #[ORM\Column(type: 'guid')]
    private string $family;

    #[ORM\Column(name: 'expires_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(name: 'used_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $usedAt = null;

    public function __construct(
        User $user,
        string $tokenHash,
        string $family,
        \DateTimeImmutable $createdAt,
        \DateTimeImmutable $expiresAt,
    ) {
        $this->user = $user;
        $this->tokenHash = $tokenHash;
        $this->family = $family;
        $this->createdAt($createdAt);
        $this->expiresAt = $expiresAt;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getFamily(): string
    {
        return $this->family;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getUsedAt(): ?\DateTimeImmutable
    {
        return $this->usedAt;
    }

    public function isExpiredAt(\DateTimeImmutable $now): bool
    {
        return $this->expiresAt <= $now;
    }
}
