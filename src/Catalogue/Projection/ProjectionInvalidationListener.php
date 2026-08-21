<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Projection;

use Ajajaj\Catalogue\Entity\ProductVariant;
use Doctrine\ORM\Event\OnFlushEventArgs;

/**
 * Re-projects the variants a flush created or changed.
 *
 * The complete P0 trigger list, and its most useful property is what is *absent*: nothing
 * time-driven. A projection row carries its own validity window and the read predicate
 * evaluates the instant, so no job has to run because a promotion started — the single most
 * useful result of the core survey, and the reverse of the obvious design
 * (docs/projection.md).
 *
 * What is left is ordinary writes: a variant created, its price changed, its availability
 * flag changed. Deletions need nothing, because the row is removed by the foreign key's
 * cascade.
 *
 * **Collected at `onFlush`, projected at `postFlush`.** The two halves cannot be one: at
 * `onFlush` the changesets exist but a new variant has no identity yet — it arrives with the
 * INSERT — and a projection keys on identity. At `postFlush` every id exists but the
 * changesets are gone. So the identities of what changed are noted in the first and used in
 * the second.
 *
 * Later dimensions bring triggers that are *not* per-variant — a price-list edit, a
 * customer-group reassignment, a VAT change — each touching arbitrarily many variants. Those
 * need a queue, and they are what makes the async projector necessary. A variant write does
 * not, so P0 projects in line.
 */
final class ProjectionInvalidationListener
{
    /**
     * Which fields make a projection stale. Deliberately not "any change": a variant's SKU
     * changing projects nothing new, and re-resolving the whole catalogue because a name was
     * corrected is how a projection becomes something people switch off.
     */
    private const array PROJECTED_INPUTS = ['price.amount', 'price.currency', 'available'];

    /** @var list<ProductVariant> */
    private array $pending = [];

    public function __construct(
        private readonly Projector $projector,
    ) {}

    public function onFlush(OnFlushEventArgs $event): void
    {
        $unitOfWork = $event->getObjectManager()->getUnitOfWork();

        foreach ($unitOfWork->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof ProductVariant) {
                $this->pending[] = $entity;
            }
        }

        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            if (!$entity instanceof ProductVariant) {
                continue;
            }

            $changed = \array_keys($unitOfWork->getEntityChangeSet($entity));

            if (\array_intersect($changed, self::PROJECTED_INPUTS) !== []) {
                $this->pending[] = $entity;
            }
        }
    }

    public function postFlush(): void
    {
        if ($this->pending === []) {
            return;
        }

        // Cleared before projecting, not after. The writer runs SQL on the same connection,
        // and anything that flushed again from here would otherwise re-enter this listener
        // with the same variants still pending and recurse.
        //
        // Per-request state on a resident service is the worker-mode hazard (CLAUDE.md), and
        // this is the one place the design has any: an exception thrown by the projector
        // below must not leave the list populated into the next request, which is why the
        // reset happens first rather than in a finally.
        $variants = $this->pending;
        $this->pending = [];

        $this->projector->project($variants);
    }
}
