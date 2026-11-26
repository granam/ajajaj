<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Entity;

use Ajajaj\Doctrine\IdentifiableEntity;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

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
#[ORM\UniqueConstraint(name: 'uniq_product_translation_product_locale', columns: ['product_id', 'locale'])]
#[ORM\UniqueConstraint(name: 'uniq_product_translation_locale_slug', columns: ['locale', 'slug'])]
// Both indexes validated in PHP as well, the same trade Product::$code makes: a slug is an
// address, so two products claiming one is an ordinary merchant mistake rather than a
// programming error, and it deserves a named field and a message instead of SQLSTATE[23505]
// as a 500. `errorPath` is what puts the violation on the member the client actually sent —
// without it a composite constraint reports against the whole object and the client is told
// something is wrong without being told what.
#[UniqueEntity(
    fields: ['locale', 'slug'],
    message: 'The slug "{{ value }}" is already used by another product in this locale.',
    errorPath: 'slug',
)]
#[UniqueEntity(
    fields: ['product', 'locale'],
    message: 'This product already has a translation in this locale.',
    errorPath: 'locale',
)]
class ProductTranslation
{
    use IdentifiableEntity;

    #[ORM\ManyToOne(targetEntity: Product::class, inversedBy: 'translations')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Product $product;

    /** BCP 47: `cs`, `pl`, `de-AT`. */
    #[ORM\Column(length: 12)]
    // Constrained as well as sized, because the column length alone is enforced only by the
    // driver: a longer tag — `zh-cmn-Hans-CN` is a real one — reached PostgreSQL and came back
    // as SQLSTATE[22001], a 500 for a request that deserved a named field and a 422. The
    // constraint is what every write path shares, so the import gets it without asking.
    #[Assert\NotBlank(message: 'A translation needs a locale.')]
    #[Assert\Length(max: 12, maxMessage: 'A locale may be at most {{ limit }} characters.')]
    private string $locale;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(message: 'A product needs a name in every locale it is translated into.')]
    #[Assert\Length(max: 255)]
    private string $name = '';

    // Slug shape is stricter than code: it goes in a URL, so it cannot carry underscores
    // or uppercase without producing two addresses for one product.
    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(message: 'A product needs a slug in every locale it is translated into.')]
    #[Assert\Length(max: 255)]
    #[Assert\Regex(pattern: '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', message: 'A slug may contain only lower-case letters, digits and single hyphens.')]
    private string $slug = '';

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description = null;

    public function __construct(Product $product, string $locale, \DateTimeImmutable $createdAt)
    {
        $this->product = $product;
        $this->locale = $locale;
        $this->createdAt($createdAt);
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
