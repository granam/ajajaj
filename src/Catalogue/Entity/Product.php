<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Entity;

use Ajajaj\Catalogue\Entity\Exceptions\ProductLacksVariant;
use Ajajaj\Doctrine\IdentifiableEntity;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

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
// `createdAt` is a published sort field, and the default one, so an unindexed listing sorts
// the whole table on every request. Declared here as well as built by a migration because
// SchemaTool compares against the mapping: an index the database has and the entity does not
// is proposed for dropping on the next diff, which fails `make check-missing-migrations`.
#[ORM\Index(fields: ['createdAt'], name: 'idx_product_created_at')]
// Validated in PHP before the write, not left to the unique index. A generated code can
// collide with one a merchant or an import supplied — the sequence behind the generator
// counts on its own and never inspects this table — and the difference between the two
// mechanisms is what an admin sees: a named field with a message they can act on, versus
// SQLSTATE[23505] from the driver. The index stays as the last line of defence.
#[UniqueEntity(fields: ['code'], message: 'A product with code {{ value }} already exists.')]
class Product
{
    use IdentifiableEntity;

    /**
     * The merchant-facing identifier, stable across renames and the key an import
     * matches on. Shoptet calls it "Kód produktu" and the shop's articles carry
     * short numeric values.
     */
    #[ORM\Column(length: 64, unique: true)]
    #[Assert\NotBlank(message: 'A product needs a code.')]
    #[Assert\Length(max: 64)]
    // Letters, digits, underscore and hyphen — the same shape Sylius allows. Deliberately
    // permissive: codes arrive from suppliers and other systems, and rejecting an
    // upstream format we merely dislike would block an import for no benefit. What it
    // does exclude is whitespace and punctuation that would break a URL or a CSV.
    #[Assert\Regex(pattern: '/^[\w-]+$/', message: 'A code may contain only letters, digits, underscores and hyphens.')]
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
    // SQL promises no row order, and getDefaultVariant() takes the first; the id breaks a tie.
    #[ORM\OrderBy(['createdAt' => 'asc', 'id' => 'asc'])]
    #[Assert\Valid]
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
    // Validation does not cross a relation on its own: without Valid, an unusable slug on
    // a translation makes the product look fine, and the failure surfaces later as a
    // broken URL rather than a rejected write.
    #[Assert\Valid]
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
    public function __construct(string $code, Money $price, \DateTimeImmutable $createdAt, ?string $sku = null)
    {
        $this->code = $code;
        $this->createdAt($createdAt);
        $this->variants = new ArrayCollection();
        $this->translations = new ArrayCollection();

        // Falls back to the product code so a single-variant product has one obvious
        // identifier rather than two. A deliberately added variant always names its own.
        // The instant travels down rather than being read again: a product and the variant
        // created with it share one creation time, which two clock reads cannot guarantee.
        $this->variants->add(new ProductVariant($this, $sku ?? $code, $price, $createdAt));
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
            throw new ProductLacksVariant($this->code);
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

    /**
     * `$createdAt` stamps a translation added later than the product itself, and is only
     * read when one is actually created — re-translating an existing locale is an edit, not
     * a creation, and must not restamp it. It defaults to the product's own creation time so
     * the common case (translating at construction) needs no clock at the call site and
     * still never reads a wall clock.
     */
    public function translate(
        string $locale,
        string $name,
        string $slug,
        ?string $description = null,
        ?\DateTimeImmutable $createdAt = null,
    ): void {
        $translation = $this->translations->get($locale)
            ?? new ProductTranslation($this, $locale, $createdAt ?? $this->createdAt);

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
