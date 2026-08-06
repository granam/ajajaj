<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Persistence;

use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\UuidV7;

final class EntityIdentityTest extends KernelTestCase
{
    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    #[Test]
    public function an_entity_has_no_identity_until_it_is_flushed(): void
    {
        $product = new Product('1560', new Money(47000, 'CZK'));

        // The accepted cost of letting PostgreSQL generate the id: one clock, so no skew
        // between application servers — but nothing to reference before the flush.
        self::assertNull($product->getId());
    }

    #[Test]
    public function postgres_assigns_a_version_7_uuid_on_flush(): void
    {
        self::bootKernel();

        $product = new Product('1560', new Money(47000, 'CZK'));
        $this->entityManager()->persist($product);
        $this->entityManager()->flush();

        // A typed UuidV7 rather than a generic Uuid: symfony/uid parses the version out
        // of the value, so this asserts Postgres really returned a v7 and not a v4.
        self::assertInstanceOf(UuidV7::class, $product->getId());
    }

    /**
     * The property the whole choice rests on: v7 sorts by creation, so an index stays
     * append-only instead of fragmenting. PostgreSQL 18's implementation is monotonic
     * within a millisecond, which is what makes this reliable rather than approximate.
     */
    #[Test]
    public function ids_generated_in_sequence_sort_in_that_order(): void
    {
        self::bootKernel();

        $codes = ['1001', '1002', '1003', '1004', '1005'];

        foreach ($codes as $code) {
            $this->entityManager()->persist(new Product($code, new Money(1000, 'CZK')));
            $this->entityManager()->flush();
        }

        $ordered = $this->entityManager()
            ->createQuery('SELECT p.code FROM ' . Product::class . ' p ORDER BY p.id ASC')
            ->getSingleColumnResult();

        self::assertSame($codes, $ordered);
    }

    /**
     * created_at is a column, never decoded from the id — otherwise every consumer is
     * coupled to the key format and a change of key strategy breaks them silently.
     */
    #[Test]
    public function creation_time_is_known_before_the_database_sees_it(): void
    {
        $product = new Product('1560', new Money(47000, 'CZK'));

        self::assertEqualsWithDelta(
            new \DateTimeImmutable(),
            $product->getCreatedAt(),
            2.0,
        );
    }
}
