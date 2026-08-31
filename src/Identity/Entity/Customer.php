<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Entity;

use Ajajaj\Doctrine\IdentifiableEntity;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Who someone is when they buy something.
 *
 * **A customer may have no {@see User} at all, and that is the important case.** Guest
 * checkout is the normal path for a Czech e-shop, so a model demanding a credential row to
 * hold an order forces a fake one — an account nobody can log into, with a password nobody
 * set, indistinguishable from a real one (docs/auth.md). Nullable here means an order can
 * belong to someone who never registered, and a later registration attaches a `User` to the
 * customer that already exists rather than starting a second history.
 *
 * The e-mail is therefore here as well as on `User`, and they are not duplicates: this one
 * is where an order is sent, and a guest has one without having the other.
 */
#[ORM\Entity]
#[ORM\Table(name: 'customer')]
#[UniqueEntity(fields: ['user'], message: 'This account already has a customer profile.')]
class Customer
{
    use IdentifiableEntity;

    /**
     * Null for a guest. Not unique-by-absence: PostgreSQL treats NULLs as distinct in a
     * unique index, so any number of guests coexist while a registered account still maps
     * to exactly one customer.
     */
    #[ORM\OneToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $user;

    /**
     * Where this customer's orders are sent.
     *
     * Deliberately **not** unique: the same address may check out as a guest repeatedly, and
     * refusing that would block a genuine purchase to enforce a tidiness nobody asked for.
     * Identity is the `User`'s job; this is a contact detail.
     */
    #[ORM\Column(length: 180)]
    #[Assert\NotBlank(message: 'A customer needs an e-mail address.')]
    #[Assert\Email(message: '{{ value }} is not a valid e-mail address.')]
    #[Assert\Length(max: 180)]
    private string $email;

    public function __construct(string $email, \DateTimeImmutable $createdAt, ?User $user = null)
    {
        $this->email = $email;
        $this->createdAt($createdAt);
        $this->user = $user;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function isGuest(): bool
    {
        return $this->user === null;
    }

    /**
     * A guest who registers keeps the customer they already were, so their order history
     * survives instead of starting again beside it.
     */
    public function register(User $user): void
    {
        $this->user = $user;
    }
}
