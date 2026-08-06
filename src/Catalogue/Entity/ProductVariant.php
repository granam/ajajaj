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
 * Stock is deliberately absent: it is an append-only ledger in its own right, not a
 * mutable column here. A warehouse adjustment and an order-driven change must travel the
 * same path, or one of them orphans the other (docs/priorities.md).
 */
#[ORM\Entity]
#[ORM\Table(name: 'product_variant')]
// Same exposure as Product::$code: a variant borrowing the product code, or one supplied
// by an import, can collide with a generated value. Caught here so the admin gets a field
// and a message rather than a driver exception.
#[UniqueEntity(fields: ['sku'], message: 'A variant with SKU "{{ value }}" already exists.')]
class ProductVariant
{
    use IdentifiableEntity;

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

    public function __construct(Product $product, string $sku, Money $price)
    {
        $this->product = $product;
        $this->sku = $sku;
        $this->createdAt = new \DateTimeImmutable();
        $this->price = $price;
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
