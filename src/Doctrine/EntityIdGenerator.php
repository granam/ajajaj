<?php

declare(strict_types=1);

namespace Ajajaj\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The seam a port to another SQL engine implements. PostgreSQL generates ours natively
 * with `uuidv7()`, which other engines lack or spell differently: MariaDB 11.4 has no
 * `UUID_v7()` while 11.8 does, and SQL Server's `NEWSEQUENTIALID()` orders by a different
 * guarantee. A port therefore supplies its own — possibly PHP-side, since
 * `Symfony\Component\Uid\Uuid::v7()` exists and the clock-skew argument that rules it out
 * here is an argument about *our* deployment, not a universal one.
 *
 * Named for what it does rather than for the engine, because the engine is the part that
 * varies.
 *
 * **Ids must increase in the order they are generated, across requests too**: `created_at`
 * holds whole seconds, and rows stored in the same one are ordered by id (a product's variants).
 *
 * **It receives no entity, so an id cannot depend on the row being persisted.** Doctrine's
 * own `generateId()` is handed the entity and this signature drops it, which forecloses
 * things like a code-derived or tenant-derived key. That is deliberate: an identifier that
 * varies with the entity is a natural key, and an entity with one declares it instead of
 * using {@see IdentifiableEntity}. Widening this later is additive if that turns out to be
 * wrong.
 *
 * The return type is `Uuid` rather than `mixed`: the *choice of engine* is the seam, and
 * the shape of an identifier is not. Widening it would push a `mixed` id through every
 * entity, repository and DTO in the core to buy a portability nobody asked for — an
 * integer-keyed port is a different core, not a different implementation of this one.
 */
interface EntityIdGenerator
{
    public function generate(EntityManagerInterface $entityManager): Uuid;
}
