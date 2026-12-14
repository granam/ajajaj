<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Entity;

use Ajajaj\Doctrine\IdentifiableEntity;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The sellable unit. Price lives here and nowhere else, which is the rule five of the
 * seven surveyed cores follow — Vendure and Medusa hold no money on the product at all
 * (docs/core-code-study.md).
 *
 * Stock *quantity* is deliberately absent: it is an append-only ledger in its own right,
 * not a mutable column here. A warehouse adjustment and an order-driven change must travel
 * the same path, or one of them orphans the other (docs/priorities.md).
 *
 * What is here is `available`, a merchant-set flag answering only "may this be sold" — the P0
 * scope, and the same single boolean the audited storefront exposes (docs/shoptet-audit.md).
 * It is read through Ajajaj\Stock, never directly: when the ledger lands, the flag stops being
 * the answer and the resolver starts summing entries, with no caller changed. Nothing may
 * treat it as a count, because it is not one.
 */
#[ORM\Entity]
#[ORM\Table(name: 'product_variant')]
// Same exposure as Product::$code: a variant borrowing the product code, or one supplied
// by an import, can collide with a generated value. Caught here so the admin gets a field
// and a message rather than a driver exception.
#[UniqueEntity(fields: ['sku'], message: 'A variant with SKU {{ value }} already exists.')]
class ProductVariant
{
    use IdentifiableEntity;

    /** Also what a replaced product gets when its body leaves `available` out. */
    public const bool AVAILABLE_BY_DEFAULT = true;

    #[ORM\ManyToOne(targetEntity: Product::class, inversedBy: 'variants')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Product $product;

    /**
     * Unique across the whole catalogue, not just within the product: a variant is what
     * a warehouse picks, an invoice lines and an import matches.
     */
    #[ORM\Column(length: 64, unique: true)]
    #[Assert\NotBlank(message: 'A variant needs a SKU.')]
    #[Assert\Length(max: 64)]
    #[Assert\Regex(pattern: '/^[\w-]+$/', message: 'A SKU may contain only letters, digits, underscores and hyphens.')]
    private string $sku;

    #[ORM\Embedded(class: Money::class)]
    private Money $price;

    /**
     * Sellable or not — never a quantity, however tempting the column is to reuse later.
     *
     * Defaults to true: a variant created without an opinion is one a merchant means to
     * sell, and defaulting to false would hide every imported product until someone noticed.
     */
    #[ORM\Column(name: 'is_available', options: ['default' => true])]
    private bool $available;

    public function __construct(
        Product $product,
        string $sku,
        Money $price,
        \DateTimeImmutable $createdAt,
        bool $available = self::AVAILABLE_BY_DEFAULT,
    ) {
        $this->product = $product;
        $this->sku = $sku;
        $this->createdAt($createdAt);
        $this->price = $price;
        $this->available = $available;
    }

    public function isAvailable(): bool
    {
        return $this->available;
    }

    public function setAvailable(bool $available): void
    {
        $this->available = $available;
    }

    public function getProduct(): Product
    {
        return $this->product;
    }

    public function getSku(): string
    {
        return $this->sku;
    }

    public function getPrice(): Money
    {
        return $this->price;
    }

    public function setPrice(Money $price): void
    {
        $this->price = $price;
    }
}
