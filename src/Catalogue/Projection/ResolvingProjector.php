<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Projection;

use Ajajaj\Catalogue\Entity\ProductVariant;
use Ajajaj\Pricing\Price\ContextFanOut;
use Ajajaj\Stock\Availability\AvailabilityResolver;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The projector: for each variant, ask every resolver at every context, hand the lot to the
 * writer.
 *
 * Thin on purpose, and thin is the point — the same argument that produced
 * `FlagAvailabilityResolver`. The interface is not proven until something implements it, and
 * the binding constraint is simpler still: an availability filter has to *work* in P0, the
 * rule forbids reading the column, so something must put the resolved value where the source
 * can read it. However thin, that is a projector.
 *
 * What it never does is decide *how* a value is stored. It produces `ProjectedValue`s and a
 * writer disposes of them, which is what keeps this class identical whether the engine that
 * filters is PostgreSQL, OpenSearch or a cache.
 */
final readonly class ResolvingProjector implements Projector
{
    /**
     * Variants are rebuilt in slices so that a full rebuild does not hold the whole
     * catalogue in memory, and so the writer sees batches it can turn into one statement
     * each.
     */
    private const int BATCH_SIZE = 200;

    public function __construct(
        private ContextFanOut $priceFanOut,
        private AvailabilityResolver $availabilityResolver,
        private ProjectedContexts $contexts,
        private ProjectionWriter $writer,
        private EntityManagerInterface $entityManager,
    ) {}

    public function project(iterable $variants): void
    {
        $batch = [];

        foreach ($variants as $variant) {
            $batch[] = $variant;

            if (\count($batch) >= self::BATCH_SIZE) {
                $this->projectBatch($batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            $this->projectBatch($batch);
        }
    }

    public function projectAll(): void
    {
        $variants = $this->entityManager
            ->getRepository(ProductVariant::class)
            ->createQueryBuilder('variant')
            ->getQuery()
            ->toIterable();

        $this->project($variants);
    }

    /**
     * @param list<ProductVariant> $variants
     */
    private function projectBatch(array $variants): void
    {
        $priceContexts = $this->contexts->priceContexts();

        $variantIds = [];
        $values = [];

        // Availability is resolved for the whole batch at once, because its resolver is
        // batched for the same reason the price one is: summing a ledger per variant is N+1
        // against whatever the ledger becomes.
        $availabilities = [];

        foreach ($this->availabilityResolver->resolveMany($variants) as $variantId => $availability) {
            $availabilities[$variantId] = $availability;
        }

        foreach ($variants as $variant) {
            $variantId = $variant->getId();
            $productId = $variant->getProduct()->getId();

            if ($variantId === null || $productId === null) {
                // A projection keys on identity, and identity arrives from PostgreSQL at
                // flush. Projecting an unflushed variant would write rows under no id at
                // all, so this is a programming error rather than a case to skip quietly.
                throw new \LogicException(
                    'A variant must be flushed before it can be projected: its identity comes from the database.',
                );
            }

            $variantId = (string) $variantId;
            $productId = (string) $productId;

            $variantIds[] = $variantId;

            $availability = $availabilities[$variantId] ?? null;

            if ($availability !== null) {
                $values[] = ProjectedValue::text(
                    variantId: $variantId,
                    productId: $productId,
                    field: ProjectedField::Availability,
                    // Availability varies with nothing today. It gains coordinates the same
                    // way price has them, once stock is per-location — the empty coordinate
                    // is a coordinate, not a special case.
                    coordinates: ProjectionCoordinates::none(),
                    value: $availability->value,
                );
            }

            foreach ($this->priceFanOut->across($variant, $priceContexts) as $index => $price) {
                // A context the resolver could not price is simply absent, and so is its
                // row. That is what makes a filter exclude an unpriced variant rather than
                // match it at zero.
                $values[] = ProjectedValue::numeric(
                    variantId: $variantId,
                    productId: $productId,
                    field: ProjectedField::PriceGross,
                    coordinates: ProjectionCoordinates::forCurrency($priceContexts[$index]->currency),
                    value: $price->gross->amount,
                    // Null in P0, because no validity windows exist yet. When they do, the
                    // window travels here and the read predicate evaluates the instant —
                    // nothing re-runs because time passed (docs/projection.md).
                    validUntil: $price->validUntil,
                );
            }
        }

        $this->writer->replace($variantIds, $values);
    }
}
