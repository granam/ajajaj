<?php

declare(strict_types=1);

namespace Ajajaj\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Id\AbstractIdGenerator;
use Symfony\Component\Uid\Uuid;

/**
 * Takes the identifier from PostgreSQL's native uuidv7(), not from PHP.
 *
 * One clock generates every id, so ordering cannot be disturbed by clock skew between
 * application servers — the failure mode that makes application-side UUIDv7 only as
 * trustworthy as NTP. PostgreSQL 18 ships uuidv7() natively, so this is not an extension
 * or a polyfill.
 *
 * The cost is a round trip per new entity. It is one cheap function call on an already
 * open connection, and it buys an id that is available *before* the INSERT — which keeps
 * relations assignable in memory, unlike an IDENTITY column whose value only exists
 * after the row is written.
 *
 * This is the PostgreSQL implementation of {@see EntityIdGenerator} and the only one this
 * project ships. It is also the sharpest reason the engine seam is a seam rather than a
 * promise of portability: the SQL is PostgreSQL's, so a port supplies its own generator,
 * and on an engine with no version-7 function gives up the single-clock argument above,
 * which is a change of guarantee rather than of dialect.
 *
 * It extends `AbstractIdGenerator` as well as implementing the interface, and both halves
 * are load-bearing. The base class is what DoctrineBundle autoconfigures the
 * `doctrine.id_generator` tag onto, which is what puts this in the locator that
 * {@see IdentifiableEntity}'s mapping resolves its service id against; the interface is
 * what a port implements instead.
 *
 * Dropping the base class fails loudly, which is worth knowing before defending against it:
 * the service leaves the locator, the ORM falls back to `new $definition['class']()`, and
 * the mapping's value is a service id rather than a class — so it throws
 * `InvalidCustomGenerator` on the first persist rather than quietly generating anything.
 */
class PostgresUuidV7EntityIdGenerator extends AbstractIdGenerator implements EntityIdGenerator
{
    public function generate(EntityManagerInterface $entityManager): Uuid
    {
        $uuid = $entityManager->getConnection()->fetchOne('SELECT uuidv7()');
        \assert(\is_string($uuid));

        return Uuid::fromString($uuid);
    }

    public function generateId(EntityManagerInterface $em, ?object $entity): Uuid
    {
        return $this->generate($em);
    }
}
