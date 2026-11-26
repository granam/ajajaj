<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Projection;

use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Entity\ProductVariant;
use Doctrine\ORM\Mapping as ORM;

/**
 * The mapping for `product_projection` — declared so Doctrine knows the table, never
 * hydrated as an object.
 *
 * A projection is derived data with no identity of its own: nothing refers to a row and
 * nothing loads one by id. `DoctrineProjectionWriter` therefore writes it through DBAL, and
 * this class exists for the two things a mapping buys that raw SQL does not:
 *
 * - `DoctrineProductSource` can name it in a DQL subquery, which is what makes filtering on
 *   a resolved value a join rather than a second round trip;
 * - `doctrine:schema:validate` describes the table instead of proposing to drop it — the
 *   same reason the code sequences are declared rather than ignored (CLAUDE.md).
 *
 * `readOnly` says the rest: the ORM will not schedule an update for one of these even if a
 * managed instance somehow appears, so the writer stays the only thing that writes here.
 * That is the property the separate table exists to make checkable — `grep` for the table
 * name rather than reasoning about what a column means.
 *
 * **This is not an `IdentifiableEntity`.** A projection row's identity *is* its coordinates,
 * so a surrogate UUID would add a column nothing reads and let the same value be written
 * twice under two ids. The composite key is the uniqueness rule, stated where the database
 * can enforce it.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'product_projection')]
#[ORM\Index(name: 'idx_product_projection_numeric_value', columns: ['field', 'coordinates', 'numeric_value'])]
#[ORM\Index(name: 'idx_product_projection_text_value', columns: ['field', 'coordinates', 'text_value'])]
class ProjectionRow
{
    /**
     * A relation rather than a bare column, so the cascade is declared where Doctrine can
     * see it: deleting a variant takes its projected values with it, which is why the
     * invalidation listener only ever handles creates and updates.
     *
     * Mapped as the identifier itself — Doctrine's identity-through-foreign-key — so no
     * surrogate id is invented for derived data whose identity is its coordinates.
     */
    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: ProductVariant::class)]
    #[ORM\JoinColumn(name: 'variant_id', nullable: false, onDelete: 'CASCADE')]
    private ProductVariant $variant;

    #[ORM\Id]
    #[ORM\Column(length: 64)]
    private string $field;

    /**
     * The canonical serialisation of the dimensions this value varies with — empty for a
     * value that varies with nothing.
     *
     * Part of the key rather than a payload: one variant has one price *per currency*, and
     * without the coordinate in the key a second currency would overwrite the first.
     */
    #[ORM\Id]
    #[ORM\Column(length: 255)]
    private string $coordinates;

    /**
     * Carried alongside the variant so a source can answer a question about a *product*
     * without joining back to discover which product a variant belongs to — the join an
     * OpenSearch implementation could not do at all.
     */
    #[ORM\ManyToOne(targetEntity: Product::class)]
    #[ORM\JoinColumn(name: 'product_id', nullable: false, onDelete: 'CASCADE')]
    private Product $product;

    /**
     * Numeric and text values are separate columns rather than one, because the storage has
     * to compare them differently: a price range is a numeric comparison, and a text column
     * would make 47000 sort below 5000.
     */
    #[ORM\Column(type: 'bigint', nullable: true)]
    private ?int $numericValue = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $textValue = null;

    /**
     * When this value starts and stops applying; null means always.
     *
     * Null on every row in P0, because there are no validity windows yet — and present
     * anyway, because the alternative is retrofitting a predicate into every query that
     * reads a projection. The window is filtered at read time against an instant bound as a
     * parameter, so nothing re-projects because time passed (docs/projection.md).
     */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $validFrom = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $validUntil = null;
}
