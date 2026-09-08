<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Projection;

use Ajajaj\Catalogue\Entity\ProductVariant;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Symfony\Contracts\Service\ResetInterface;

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
final class ProjectionInvalidationListener implements ResetInterface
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

        // Overwritten, never appended to, so one flush's collection cannot accumulate onto
        // another's. See onClear() for the other half of that.
        $this->pending = [];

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

    /**
     * Drops what a failed flush collected.
     *
     * A flush that throws never reaches `postFlush`, so without this the entities stay
     * queued — and under worker mode the kernel is resident, so the *next* request's flush
     * drains them: rows projected from a transaction that rolled back, through entities
     * detached from the manager that is now handling someone else's request.
     *
     * `onClear` is the right hook because Doctrine closes the manager on a failed flush and
     * clearing it is how it is put back into use, so this fires exactly when the collected
     * entities have stopped being meaningful. It also covers a deliberate `clear()`
     * mid-transaction, which detaches them just as thoroughly.
     */
    public function onClear(): void
    {
        $this->pending = [];
    }

    /**
     * The same drop as `onClear`, on the boundary the kernel guarantees rather than the one
     * Doctrine happens to provide: a request that dies between `onFlush` and `postFlush`
     * reaches neither hook, and its entities would otherwise be drained by whichever
     * request the worker handled next.
     */
    public function reset(): void
    {
        $this->pending = [];
    }

    public function postFlush(): void
    {
        if ($this->pending === []) {
            return;
        }

        // Cleared before projecting, not after — defensively. No test demonstrates the
        // difference, and that is worth stating rather than implying one exists: a nested
        // flush from inside the projector finds a clean unit of work, so it collects nothing
        // and re-projects nothing whichever order this uses. The ordering costs nothing and
        // removes the question for a future projector that does write through the manager.
        $variants = $this->pending;
        $this->pending = [];

        $this->projector->project($variants);
    }
}
