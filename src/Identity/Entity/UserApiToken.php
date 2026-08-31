<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Entity;

use Ajajaj\Doctrine\IdentifiableEntity;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;

/**
 * An opaque bearer token identifying one user.
 *
 * **Opaque now, JWT later, and the request shape is identical either way.** A client sends
 * `Authorization: Bearer <token>` here and will send `Authorization: Bearer <jwt>` afterwards,
 * so swapping the authenticator changes no client, no test and no `vary` header. HTTP Basic
 * would have been simpler today and would have made that migration client-visible.
 *
 * **Only a hash is stored.** A token is a credential, so the table must not be a list of
 * working credentials: a database dump, a backup or a read-only replica would otherwise hand
 * over every account. SHA-256 without a salt rather than a password hash, deliberately — the
 * token is 256 bits of randomness we generated, so it is not guessable and needs no work
 * factor, while a per-token salt would make lookup a table scan instead of an index hit.
 *
 * Expiry is nullable and null everywhere today. It exists now because adding it later means
 * deciding what every existing token means, and the honest answer at that point is "unknown".
 */
#[ORM\Entity]
#[ORM\Table(name: 'user_api_token')]
#[UniqueEntity(fields: ['tokenHash'], message: 'This token already exists.')]
class UserApiToken
{
    use IdentifiableEntity;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(name: 'token_hash', length: 64, unique: true)]
    private string $tokenHash;

    /**
     * What this token is for, so a person can revoke the right one — "CI", "Jarda's laptop".
     */
    #[ORM\Column(length: 100)]
    private string $label;

    #[ORM\Column(name: 'expires_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $expiresAt;

    public function __construct(
        User $user,
        string $tokenHash,
        string $label,
        \DateTimeImmutable $createdAt,
        ?\DateTimeImmutable $expiresAt = null,
    ) {
        $this->user = $user;
        $this->tokenHash = $tokenHash;
        $this->label = $label;
        $this->createdAt($createdAt);
        $this->expiresAt = $expiresAt;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getExpiresAt(): ?\DateTimeImmutable
    {
        return $this->expiresAt;
    }

    /**
     * The instant is passed in rather than read here: an entity is not DI-managed and cannot
     * hold the clock, and a token that decided expiry from the wall clock could not be tested
     * with a MockClock (CLAUDE.md).
     */
    public function isExpiredAt(\DateTimeImmutable $now): bool
    {
        return $this->expiresAt !== null && $this->expiresAt <= $now;
    }
}
