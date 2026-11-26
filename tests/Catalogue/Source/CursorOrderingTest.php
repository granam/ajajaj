<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Source;

use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Source\Criteria;
use Ajajaj\Catalogue\Source\Exceptions\CursorInvalid;
use Ajajaj\Catalogue\Source\ProductSource;
use Ajajaj\Catalogue\Source\SortDirection;
use Ajajaj\Tests\FixedClock;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Driven through `Criteria` rather than the endpoint because the case that matters is not
 * reachable over HTTP yet: two orderings of *equal width*. With only `code` and `createdAt`
 * sortable and `code` the tiebreaker, every pair of orderings the API accepts differs in
 * length — so a criteria states the ordering directly to ask what a third sort field will.
 */
class CursorOrderingTest extends KernelTestCase
{
    private const array PRODUCT_CODES = ['2001', '2002', '2003'];

    private const int CATALOGUE_SIZE = 3;

    private ProductSource $productSource;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->productSource = self::getContainer()->get(ProductSource::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        foreach (self::PRODUCT_CODES as $code) {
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

        $this->expectException(CursorInvalid::class);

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

        $this->expectException(CursorInvalid::class);

        $this->productSource->matching($descending);
    }

    /**
     * The shape a cursor had before it recorded its ordering, which a client that saved one
     * across the change still holds. The payload is client-supplied, so this is a 400.
     */
    #[Test]
    public function a_cursor_without_a_recorded_ordering_is_unreadable(): void
    {
        $criteria = new Criteria(limit: 1, after: self::encode(['1560']));
        $criteria->sortBy('code');

        $this->expectException(CursorInvalid::class);

        $this->productSource->matching($criteria);
    }

    /**
     * Anything but the instant `encodeCursor()` writes, which `new \DateTimeImmutable()`
     * would have taken: `now` and `''` evaluate against the wall clock, so the position a
     * cursor names would move between requests and be read from a clock this project
     * routes through a seam. Year zero is the one that is *well formed* — PHP has one and
     * PostgreSQL does not, so it parses cleanly here and overflows on the way into the
     * query.
     */
    #[Test]
    #[TestWith(['not-an-instant'])]
    #[TestWith(['now'])]
    #[TestWith([''])]
    #[TestWith(['tomorrow'])]
    #[TestWith(['2026-13-45T99:99:99.000+02:00'])]
    #[TestWith(['2026-09-08T22:28:41.000+02:00 and then some'])]
    #[TestWith(['0000-01-01T00:00:00.000+00:00'])]
    #[TestWith(['0000-06-15T12:00:00.000+14:00'])]
    public function a_cursor_naming_anything_but_an_encoded_instant_is_unreadable(string $instant): void
    {
        $criteria = new Criteria(limit: 1, after: $this->reissuedWithValues(['createdAt', 'code'], [$instant, '1560']));
        $criteria->sortBy('createdAt');
        $criteria->sortBy('code');

        $this->expectException(CursorInvalid::class);

        $this->productSource->matching($criteria);
    }

    /**
     * The encoder only ever writes strings. A nested array reaches the query builder and
     * fails there as a datatype mismatch — a 500 leaking SQL — while a null or an object
     * binds and answers a page resuming from nowhere the client asked for, which reads to
     * it as the end of the collection.
     */
    #[Test]
    #[TestWith([null])]
    #[TestWith([true])]
    #[TestWith([42])]
    #[TestWith([['nested', 'array']])]
    #[TestWith([['x' => 1]])]
    public function a_cursor_whose_value_is_not_a_string_is_unreadable(mixed $value): void
    {
        $criteria = new Criteria(limit: 1, after: $this->reissuedWithValues(['code'], [$value]));
        $criteria->sortBy('code');

        $this->expectException(CursorInvalid::class);

        $this->productSource->matching($criteria);
    }

    /**
     * A value filed under a key the encoder never uses. Re-indexing the list would promote
     * it to the leading position, so a crafted cursor matching only on its own count would
     * resume from somewhere the client never asked for.
     */
    #[Test]
    public function a_cursor_whose_values_are_keyed_off_position_is_unreadable(): void
    {
        $criteria = new Criteria(limit: 1, after: $this->reissuedWithValues(['code'], ['9' => '1560']));
        $criteria->sortBy('code');

        $this->expectException(CursorInvalid::class);

        $this->productSource->matching($criteria);
    }

    /**
     * A NUL byte survives JSON, base64 and the URL intact, and neither layer below tolerates
     * one. On the plain-string path libpq truncates the bound parameter there, so a cursor
     * naming `14<NUL>9` resumes from `14` — a different page, answered 200. On the instant
     * path `createFromFormat()` throws a ValueError before it can report a string unparsable.
     */
    #[Test]
    #[TestWith(['code', "14\x009"])]
    #[TestWith(['code', "\x001434"])]
    #[TestWith(['code', "1350\x00"])]
    #[TestWith(['createdAt', "2026-01-15T10:00:00.000+00:00\x00x"])]
    #[TestWith(['createdAt', "\x002026-01-15T10:00:00.000+00:00"])]
    public function a_cursor_value_holding_a_null_byte_is_unreadable(string $field, string $value): void
    {
        $fields = $field === 'createdAt' ? ['createdAt', 'code'] : ['code'];
        $values = $field === 'createdAt' ? [$value, '2001'] : [$value];

        $criteria = new Criteria(limit: 1, after: $this->reissuedWithValues($fields, $values));

        foreach ($fields as $sortField) {
            $criteria->sortBy($sortField);
        }

        $this->expectException(CursorInvalid::class);

        $this->productSource->matching($criteria);
    }

    /**
     * The years the engine does store, so the range check refuses year zero rather than
     * every old instant. The extreme offset is the boundary worth pinning: it is year zero
     * once resolved to UTC, and still correct to accept, because the column is `timestamp
     * without time zone` and Doctrine binds the local wall-clock string.
     *
     * Each names the page it should reach rather than "some rows": year 9999 is after every
     * fixture, so an ascending page from there is legitimately empty, and demanding rows
     * would fail on a correct answer.
     */
    #[Test]
    #[TestWith(['0001-01-01T00:00:00.000+00:00', self::CATALOGUE_SIZE])]
    #[TestWith(['0001-01-01T00:00:00.000+14:00', self::CATALOGUE_SIZE])]
    #[TestWith(['1000-01-01T00:00:00.000+00:00', self::CATALOGUE_SIZE])]
    #[TestWith(['9999-12-31T23:59:59.999+00:00', 0])]
    public function a_cursor_naming_a_storable_year_pages_from_it(string $instant, int $reached): void
    {
        $criteria = new Criteria(
            limit: self::CATALOGUE_SIZE,
            after: $this->reissuedWithValues(['createdAt', 'code'], [$instant, '0000']),
        );
        $criteria->sortBy('createdAt');
        $criteria->sortBy('code');

        self::assertCount($reached, $this->productSource->matching($criteria)->ids());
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
     * A cursor the source really issued, with only its values replaced.
     *
     * Rather than writing the payload's shape out by hand: a second copy of the format
     * keeps passing when encode and decode drift apart, which is the one thing a test over
     * a crafted cursor is placed to catch.
     *
     * @param list<string>       $fields
     * @param array<mixed, mixed> $values
     */
    private function reissuedWithValues(array $fields, array $values): string
    {
        $criteria = new Criteria(limit: 1);

        foreach ($fields as $field) {
            $criteria->sortBy($field);
        }

        $issued = $this->productSource->matching($criteria)->nextAfter;
        self::assertNotNull($issued, 'The source issued no cursor to rewrite.');

        $payload = \json_decode(
            (string) \base64_decode(\strtr($issued, '-_', '+/'), strict: false),
            true,
            flags: \JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($payload);

        $payload['values'] = $values;

        return self::encode($payload);
    }

    private static function encode(mixed $payload): string
    {
        return \rtrim(
            \strtr(\base64_encode(\json_encode($payload, \JSON_THROW_ON_ERROR)), '+/', '-_'),
            '=',
        );
    }
}
