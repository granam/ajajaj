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
 */
final class PostgresUuidV7Generator extends AbstractIdGenerator
{
    public function generateId(EntityManagerInterface $em, ?object $entity): Uuid
    {
        $uuid = $em->getConnection()->fetchOne('SELECT uuidv7()');
        \assert(\is_string($uuid));

        return Uuid::fromString($uuid);
    }
}
