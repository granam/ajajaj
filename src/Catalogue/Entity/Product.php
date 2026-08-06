<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Entity;

use Ajajaj\Catalogue\Exception\ProductWithoutVariant;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Ajajaj\Doctrine\IdentifiableEntity;
use Doctrine\ORM\Mapping as ORM;

/**
 * A product is what the catalogue is about; a {@see ProductVariant} is what is actually
 * sold. The product carries identity, naming and classification — never price or stock,
 * which belong to the variant.
 *
 * The shop sells no variant-bearing articles today (audited 2026-08-05: no selectors,
 * gift sets are plain products, multi-packs are separate products). The split exists
 * anyway because it decides *which table price and stock live in*, and moving them later
 * is the expensive kind of migration. See docs/product-model.md.
 */
#[ORM\Entity]
#[ORM\Table(name: 'product')]
class Product
{
    use IdentifiableEntity;

    /**
     * The merchant-facing identifier, stable across renames and the key an import
     * matches on. Shoptet calls it "Kód produktu" and the shop's articles carry
     * short numeric values.
     */
    #[ORM\Column(length: 64, unique: true)]
    private string $code;

    /**
     * @var Collection<int, ProductVariant>
     */
    #[ORM\OneToMany(
        targetEntity: ProductVariant::class,
        mappedBy: 'product',
        cascade: ['persist', 'remove'],
        orphanRemoval: true,
    )]
    private Collection $variants;

    /**
     * @var Collection<string, ProductTranslation>
     */
    #[ORM\OneToMany(
        targetEntity: ProductTranslation::class,
        mappedBy: 'product',
        cascade: ['persist', 'remove'],
        orphanRemoval: true,
        indexBy: 'locale',
    )]
    private Collection $translations;

    /**
     * A product always has at least one variant, created here rather than left to the
     * caller. Without this the API can return a product with no price, and every
     * consumer needs a null check for a state that should not exist.
     *
     * The code is required here and generated *outside* — see ProductFactory. An entity
     * that reached for a sequence in its own constructor would need a database
     * connection, which is exactly the persistence leak the interface-first rule exists
     * to prevent.
     */
    public function __construct(string $code, Money $price, ?string $sku = null)
    {
        $this->code = $code;
        $this->createdAt = new \DateTimeImmutable();
        $this->variants = new ArrayCollection();
        $this->translations = new ArrayCollection();

        // Falls back to the product code so a single-variant product has one obvious
        // identifier rather than two. A deliberately added variant always names its own.
        $this->variants->add(new ProductVariant($this, $sku ?? $code, $price));
    }

    public function getCode(): string
    {
        return $this->code;
    }

    /**
     * @return Collection<int, ProductVariant>
     */
    public function getVariants(): Collection
    {
        return $this->variants;
    }

    /**
     * The variant a product without variant selection is really about. Until option
     * types exist every product has exactly one, and the API reports its price and
     * stock as if they belonged to the product itself.
     */
    public function getDefaultVariant(): ProductVariant
    {
        $first = $this->variants->first();

        if ($first === false) {
            throw new ProductWithoutVariant($this->code);
        }

        return $first;
    }

    public function addVariant(ProductVariant $variant): void
    {
        if (!$this->variants->contains($variant)) {
            $this->variants->add($variant);
        }
    }

    /**
     * @return Collection<string, ProductTranslation>
     */
    public function getTranslations(): Collection
    {
        return $this->translations;
    }

    public function translate(string $locale, string $name, string $slug, ?string $description = null): void
    {
        $translation = $this->translations->get($locale)
            ?? new ProductTranslation($this, $locale);

        $translation->setName($name);
        $translation->setSlug($slug);
        $translation->setDescription($description);

        $this->translations->set($locale, $translation);
    }

    /**
     * Returns the translation for exactly this locale, without falling back. Resolving a
     * fallback is a service's job, not the entity's: it needs the locale tree, and the
     * caller has to learn *which* locale answered so the response can disclose it.
     */
    public function getTranslation(string $locale): ?ProductTranslation
    {
        return $this->translations->get($locale);
    }
}
