<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Per-locale text for a product. A separate table rather than a JSON column, because
 * resolving a slug is a lookup — `WHERE locale = 'cs' AND slug = ?` has to use an index,
 * and a JSON column cannot give that cheaply.
 *
 * The slug is translated, not shared: `/kolagen` in Czech and `/kollagen` in German are
 * the same product under two addresses. Retrofitting that after URLs are published is a
 * redirect-table problem, so it is settled here.
 */
#[ORM\Entity]
#[ORM\Table(name: 'product_translation')]
#[ORM\UniqueConstraint(name: 'product_locale', columns: ['product_id', 'locale'])]
#[ORM\UniqueConstraint(name: 'locale_slug', columns: ['locale', 'slug'])]
class ProductTranslation
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Product::class, inversedBy: 'translations')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Product $product;

    /** BCP 47: `cs`, `pl`, `de-AT`. */
    #[ORM\Column(length: 12)]
    private string $locale;

    #[ORM\Column(length: 255)]
    private string $name = '';

    #[ORM\Column(length: 255)]
    private string $slug = '';

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description = null;

    public function __construct(Product $product, string $locale)
    {
        $this->product = $product;
        $this->locale = $locale;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getProduct(): Product
    {
        return $this->product;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): void
    {
        $this->slug = $slug;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): void
    {
        $this->description = $description;
    }
}
