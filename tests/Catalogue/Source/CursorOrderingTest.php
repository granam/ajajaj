<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Source;

use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Source\Criteria;
use Ajajaj\Catalogue\Source\InvalidCursor;
use Ajajaj\Catalogue\Source\ProductSource;
use Ajajaj\Catalogue\Source\SortDirection;
use Ajajaj\Tests\FixedClock;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Driven through `Criteria` rather than the endpoint because the case that matters is not
 * reachable over HTTP yet: two orderings of *equal width*. With only `code` and `createdAt`
 * sortable and `code` the tiebreaker, every pair of orderings the API accepts differs in
 * length — so a criteria states the ordering directly to ask what a third sort field will.
 */
final class CursorOrderingTest extends KernelTestCase
{
    private ProductSource $productSource;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->productSource = self::getContainer()->get(ProductSource::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        foreach (['2001', '2002', '2003'] as $code) {
            $this->entityManager->persist(new Product($code, new Money(10000, 'CZK'), FixedClock::instant()));
        }

        $this->entityManager->flush();
    }

    /**
     * Reusing the cursor binds a `createdAt` instant into a comparison against `code` — a
     * page resumed from an arbitrary position, answered 200.
     */
    #[Test]
    public function a_cursor_is_refused_by_an_ordering_of_the_same_width_on_another_field(): void
    {
        $byCreatedAt = new Criteria(limit: 1);
        $byCreatedAt->sortBy('createdAt');
        $byCreatedAt->sortBy('code');

        $cursor = $this->productSource->matching($byCreatedAt)->nextAfter;
        self::assertNotNull($cursor);

        $byCode = new Criteria(limit: 1, after: $cursor);
        $byCode->sortBy('code');
        $byCode->sortBy('createdAt');

        $this->expectException(InvalidCursor::class);

        $this->productSource->matching($byCode);
    }

    /**
     * Same fields, same width, opposite meaning — so a cursor reused after flipping the
     * direction walks backwards from the position, and the client is told nothing.
     */
    #[Test]
    public function a_cursor_is_refused_by_the_opposite_direction(): void
    {
        $ascending = new Criteria(limit: 1);
        $ascending->sortBy('code');

        $cursor = $this->productSource->matching($ascending)->nextAfter;
        self::assertNotNull($cursor);

        $descending = new Criteria(limit: 1, after: $cursor);
        $descending->sortBy('code', SortDirection::Descending);

        $this->expectException(InvalidCursor::class);

        $this->productSource->matching($descending);
    }

    /**
     * The shape a cursor had before it recorded its ordering, which a client that saved one
     * across the change still holds. The payload is client-supplied, so this is a 400.
     */
    #[Test]
    public function a_cursor_without_a_recorded_ordering_is_unreadable(): void
    {
        $criteria = new Criteria(limit: 1, after: self::cursorFrom(['1560']));
        $criteria->sortBy('code');

        $this->expectException(InvalidCursor::class);

        $this->productSource->matching($criteria);
    }

    /**
     * `new \DateTimeImmutable()` throws on a string it cannot parse, and the string is the
     * client's — so uncaught, a hand-written cursor answers 500 where every other malformed
     * one answers 400.
     */
    #[Test]
    public function a_cursor_whose_instant_cannot_be_parsed_is_unreadable(): void
    {
        $criteria = new Criteria(limit: 1, after: self::cursorFrom([
            'sort' => [['createdAt', 'asc'], ['code', 'asc']],
            'values' => ['not-an-instant', '1560'],
        ]));
        $criteria->sortBy('createdAt');
        $criteria->sortBy('code');

        $this->expectException(InvalidCursor::class);

        $this->productSource->matching($criteria);
    }

    /**
     * The other half of the guard: without it, refusing every cursor would pass the tests
     * above.
     */
    #[Test]
    public function the_ordering_that_issued_a_cursor_reads_it_back(): void
    {
        $criteria = new Criteria(limit: 1);
        $criteria->sortBy('code');

        $first = $this->productSource->matching($criteria);
        self::assertNotNull($first->nextAfter);

        $continued = new Criteria(limit: 1, after: $first->nextAfter);
        $continued->sortBy('code');

        $second = $this->productSource->matching($continued);

        self::assertNotSame([], $second->ids());
        self::assertNotSame($first->ids(), $second->ids());
    }

    /**
     * Encodes a payload the way the source does, so a test can hand it one the source would
     * never produce.
     */
    private static function cursorFrom(mixed $payload): string
    {
        return \rtrim(
            \strtr(\base64_encode(\json_encode($payload, \JSON_THROW_ON_ERROR)), '+/', '-_'),
            '=',
        );
    }
}
