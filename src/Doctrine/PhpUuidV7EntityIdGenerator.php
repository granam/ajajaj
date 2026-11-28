<?php

declare(strict_types=1);

namespace Ajajaj\MariaDbPort\Doctrine;

use Ajajaj\Doctrine\EntityIdGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Id\AbstractIdGenerator;
use Symfony\Component\Uid\Uuid;

/**
 * Made in PHP because MariaDB 11.4 has no `UUID_v7()`, which gives up the core's single
 * database clock. The base class is what puts the service in DoctrineBundle's generator
 * locator, where the core's entity mapping looks it up.
 */
class PhpUuidV7EntityIdGenerator extends AbstractIdGenerator implements EntityIdGenerator
{
    public function generate(EntityManagerInterface $entityManager): Uuid
    {
        return Uuid::v7();
    }

    public function generateId(EntityManagerInterface $em, ?object $entity): Uuid
    {
        return $this->generate($em);
    }
}
