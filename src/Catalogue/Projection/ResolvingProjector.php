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
    public function __construct(
        private ContextFanOut $priceFanOut,
        private AvailabilityResolver $availabilityResolver,
        private ProjectedContexts $contexts,
        private ProjectionWriter $writer,
        private EntityManagerInterface $entityManager,
        /**
         * How many variants are resolved and written before the next slice.
         *
         * Bounds the writer's work per round. It does *not* on its own bound memory — every
         * variant `toIterable()` streams stays in the identity map — so `projectAll()` clears
         * between batches, which is where that property actually comes from.
         *
         * Injected rather than a constant so a test can cross a boundary without persisting
         * a realistic batch's worth of fixtures; the behaviour at the boundary is the whole
         * of what there is to test here.
         */
        private int $batchSize = 200,
    ) {}

    public function project(iterable $variants): void
    {
        $batch = [];

        foreach ($variants as $variant) {
            $batch[] = $variant;

            if (\count($batch) >= $this->batchSize) {
                $this->projectBatch($batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            $this->projectBatch($batch);
        }
    }

    /**
     * Clears the manager between batches, which is what keeps a full rebuild's memory flat.
     *
     * `toIterable()` streams rows but hydrates each into the identity map, so without this a
     * rebuild holds the entire catalogue by the end — the case this method exists for.
     *
     * Only here, never in `project()`: that one runs from inside a flush, where clearing
     * would detach the very entities the caller is mid-way through persisting.
     */
    public function projectAll(): void
    {
        $batch = [];

        $variants = $this->entityManager
            ->getRepository(ProductVariant::class)
            ->createQueryBuilder('variant')
            ->getQuery()
            ->toIterable();

        foreach ($variants as $variant) {
            $batch[] = $variant;

            if (\count($batch) >= $this->batchSize) {
                $this->projectBatch($batch);
                $batch = [];

                // After the batch is written, not before: projectBatch() reads the variants'
                // ids and their products, both of which a clear would detach.
                $this->entityManager->clear();
            }
        }

        if ($batch !== []) {
            $this->projectBatch($batch);
        }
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

            // Absent rather than skipped: `replace()` deletes first, so a variant the
            // resolver omitted would lose its availability row and vanish from every
            // availability filter — a hole in the catalogue with nothing to show for it.
            // A resolver that cannot answer for a variant it was handed is broken, and
            // this is the same call as the unflushed-identity guard above.
            //
            // Distinct from a price, which is legitimately absent for a currency nothing is
            // priced in. Availability has no coordinate to be absent at: every variant is
            // either sellable or not.
            $availability = $availabilities[$variantId]
                ?? throw new \LogicException(\sprintf(
                    '%s::resolveMany() returned nothing for variant "%s"; every variant it is handed must be answered.',
                    $this->availabilityResolver::class,
                    $variant->getSku(),
                ));

            $values[] = ProjectedValue::text(
                variantId: $variantId,
                productId: $productId,
                field: ProjectedField::Availability,
                // Availability varies with nothing today. It gains coordinates the same way
                // price has them, once stock is per-location — the empty coordinate is a
                // coordinate, not a special case.
                coordinates: ProjectionCoordinates::none(),
                value: $availability->value,
            );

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
                    // ResolvedPrice carries only an end, so a window that has not opened yet
                    // cannot be expressed and validFrom is never written. Harmless while
                    // nothing sets validUntil either, and the thing to fix first when a
                    // resolver starts producing windows — a start date is what makes
                    // projecting tomorrow's promotion today possible at all.
                    validUntil: $price->validUntil,
                );
            }
        }

        $this->writer->replace($variantIds, $values);
    }
}
