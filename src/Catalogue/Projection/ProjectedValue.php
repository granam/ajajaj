<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Projection;

/**
 * One resolved value, at one coordinate, for one subject — the entire payload that crosses
 * the projection seam.
 *
 * Nothing here names SQL, Doctrine, an index or a key format. That is what lets a writer
 * store this as a table row, an indexed document field or a sorted-set member without the
 * resolver or the projector learning which — the leak
 * {@see docs/projection.md} exists to prevent is a resolver being asked for something
 * queryable rather than for a value.
 *
 * The subject is a **variant**, because price and availability both live on the variant and
 * never on the product. The product id travels alongside so a source can answer a question
 * about a product ("any variant in this range") without joining back to find out which
 * product a variant belongs to — that join is the one an OpenSearch implementation could
 * not do at all.
 */
final readonly class ProjectedValue
{
    private function __construct(
        public string $variantId,
        public string $productId,
        public ProjectedField $field,
        public ProjectionCoordinates $coordinates,
        /**
         * Numeric fields carry an int; the rest carry a string. Split rather than a single
         * `mixed`, because the storage has to know which of the two to compare as, and a
         * value that decides that for itself gets it wrong the moment a price of "0"
         * arrives as a string.
         */
        public ?int $numericValue,
        public ?string $textValue,
        /**
         * When this value starts and stops applying. Null means "always", which is every
         * row in P0.
         *
         * **The window is carried, not baked out.** A projector writes every window's value
         * at once and the read predicate filters on the instant — so nothing has to re-run
         * because time passed. Shopware, Medusa and Spree all do this and need zero
         * scheduled jobs for validity; Saleor and Sylius materialise the window's outcome
         * instead and both had to build re-materialisation machinery with an unguarded
         * interval where the stored answer is wrong (docs/projection.md).
         *
         * P0 writes null on both, because there are no validity windows yet. The columns
         * and the predicate exist anyway: retrofitting them means revisiting every query
         * that reads a projection, and the cost of carrying two null columns is nothing.
         */
        public ?\DateTimeImmutable $validFrom,
        public ?\DateTimeImmutable $validUntil,
    ) {}

    public static function numeric(
        string $variantId,
        string $productId,
        ProjectedField $field,
        ProjectionCoordinates $coordinates,
        int $value,
        ?\DateTimeImmutable $validFrom = null,
        ?\DateTimeImmutable $validUntil = null,
    ): self {
        if (!$field->isNumeric()) {
            throw new \LogicException(\sprintf(
                'Field "%s" is not numeric; project it as text.',
                $field->value,
            ));
        }

        return new self($variantId, $productId, $field, $coordinates, $value, null, $validFrom, $validUntil);
    }

    public static function text(
        string $variantId,
        string $productId,
        ProjectedField $field,
        ProjectionCoordinates $coordinates,
        string $value,
        ?\DateTimeImmutable $validFrom = null,
        ?\DateTimeImmutable $validUntil = null,
    ): self {
        if ($field->isNumeric()) {
            throw new \LogicException(\sprintf(
                'Field "%s" is numeric; project it as a number.',
                $field->value,
            ));
        }

        return new self($variantId, $productId, $field, $coordinates, null, $value, $validFrom, $validUntil);
    }
}
