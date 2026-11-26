<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Entity;

use Ajajaj\Doctrine\IdentifiableEntity;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Who someone is when they administer the shop.
 *
 * A profile on top of {@see User} rather than a second credential entity, so there is one
 * authentication path and one place to revoke. What lives here is what only an administrator
 * has — a display name today, later a preferred admin locale, a last-seen stamp, 2FA
 * enrolment — none of which a shopper needs and none of which belongs on the credential.
 *
 * **Its `User` is required, unlike a Customer's.** An administrator who cannot log in is not
 * a thing; a customer who cannot is the normal case.
 */
#[ORM\Entity]
#[ORM\Table(name: 'admin_user')]
#[UniqueEntity(fields: ['user'], message: 'This account already has an administrator profile.')]
class AdminUser
{
    use IdentifiableEntity;

    #[ORM\OneToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(message: 'An administrator needs a display name.')]
    #[Assert\Length(max: 255)]
    private string $displayName;

    public function __construct(User $user, string $displayName, \DateTimeImmutable $createdAt)
    {
        $this->user = $user;
        $this->displayName = $displayName;
        $this->createdAt($createdAt);
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getDisplayName(): string
    {
        return $this->displayName;
    }

    public function setDisplayName(string $displayName): void
    {
        $this->displayName = $displayName;
    }
}
