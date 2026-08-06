<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Entity;

use Doctrine\ORM\Mapping as ORM;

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
class ProductVariant
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Product::class, inversedBy: 'variants')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Product $product;

    /**
     * Unique across the whole catalogue, not just within the product: a variant is what
     * a warehouse picks, an invoice lines and an import matches.
     */
    #[ORM\Column(length: 64, unique: true)]
    private string $sku;

    #[ORM\Embedded(class: Money::class)]
    private Money $price;

    public function __construct(Product $product, string $sku, Money $price)
    {
        $this->product = $product;
        $this->sku = $sku;
        $this->price = $price;
    }

    public function getId(): ?int
    {
        return $this->id;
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
