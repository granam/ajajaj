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
 * A cursor is only meaningful against the ordering that produced it, so the source has to
 * refuse one issued under a different ordering.
 *
 * Driven through `Criteria` rather than through the endpoint because the case that matters
 * most is not reachable over HTTP yet: two orderings of *equal width*. `code` is both the
 * only sortable field besides `createdAt` and the tiebreaker appended to every other
 * ordering, so today every pair of orderings the API accepts happens to differ in length —
 * which is exactly what let a check on the count pass for a check on the ordering. Here the
 * criteria states the ordering directly, so the guard can be asked the question the API will
 * start asking it the day a third sort field is added.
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
     * The case a check on arity cannot see, and the one a third sort field brings into
     * reach: two orderings the same width apart, differing only in which column the leading
     * value belongs to. Reusing the cursor would bind a `createdAt` instant into a
     * comparison against `code` — a page resumed from an arbitrary position, answered 200.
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
     * Direction is part of an ordering too. Same fields, same width, opposite meaning — so
     * a cursor reused after flipping it walks backwards from the position instead of
     * forwards, and the client is told nothing.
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
     * A cursor holding only its values — the shape this one used to have, and the shape a
     * client that saved one across the change still holds. Unreadable rather than a 500:
     * the payload is client-supplied, so every way of malforming it is a 400.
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
     * client's — so without catching it a hand-written cursor answers 500 where every other
     * malformed one answers 400.
     */
    #[Test]
    public function a_cursor_whose_instant_cannot_be_parsed_is_unreadable(): void
    {
        $criteria = new Criteria(limit: 1, after: self::cursorFrom([
            'sort' => ['createdAt:asc', 'code:asc'],
            'values' => ['not-an-instant', '1560'],
        ]));
        $criteria->sortBy('createdAt');
        $criteria->sortBy('code');

        $this->expectException(InvalidCursor::class);

        $this->productSource->matching($criteria);
    }

    /**
     * The other half of the guard, without which refusing everything would pass the tests
     * above: the ordering that issued the cursor still reads it.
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
     * Encodes a payload the way the source does, so a test can hand it one the source
     * would never produce.
     */
    private static function cursorFrom(mixed $payload): string
    {
        return \rtrim(
            \strtr(\base64_encode(\json_encode($payload, \JSON_THROW_ON_ERROR)), '+/', '-_'),
            '=',
        );
    }
}
