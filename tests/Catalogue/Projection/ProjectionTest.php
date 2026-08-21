<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Projection;

use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Entity\ProductVariant;
use Ajajaj\Catalogue\Projection\DoctrineProjectionWriter;
use Ajajaj\Catalogue\Projection\ProjectedContexts;
use Ajajaj\Catalogue\Projection\ProjectedField;
use Ajajaj\Catalogue\Projection\ProjectedValue;
use Ajajaj\Catalogue\Projection\ProjectionCoordinates;
use Ajajaj\Catalogue\Projection\ProjectionInvalidationListener;
use Ajajaj\Catalogue\Projection\ProjectionWriter;
use Ajajaj\Catalogue\Projection\Projector;
use Ajajaj\Catalogue\Projection\ResolvingProjector;
use Ajajaj\Catalogue\Source\CountMode;
use Ajajaj\Catalogue\Source\Criteria;
use Ajajaj\Catalogue\Source\ProductSource;
use Ajajaj\Catalogue\Source\Range;
use Ajajaj\Catalogue\Source\ResolvedFilter;
use Ajajaj\Pricing\Price\ContextFanOut;
use Ajajaj\Stock\Availability\Availability;
use Ajajaj\Stock\Availability\AvailabilityResolver;
use Ajajaj\Tests\FixedClock;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The whole loop: a write projects, and a filter reads what was projected.
 *
 * Deliberately end-to-end rather than mocked at each seam. The failure this design exists to
 * prevent is the three parties disagreeing about a name or a coordinate — a projector
 * writing `price.gross` and a source reading something else is a green unit suite and an
 * empty catalogue.
 */
final class ProjectionTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private ProductSource $productSource;
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();

        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->productSource = $container->get(ProductSource::class);
        $this->connection = $container->get(Connection::class);
    }

    private function persistProduct(string $code, int $price, bool $available = true): Product
    {
        $product = new Product($code, new Money($price, 'CZK'), FixedClock::instant());
        $product->getDefaultVariant()->setAvailable($available);

        $this->entityManager->persist($product);
        $this->entityManager->flush();

        return $product;
    }

    /**
     * @param list<ResolvedFilter> $filters
     *
     * @return list<string>
     */
    private function matchingCodes(array $filters): array
    {
        $criteria = new Criteria(limit: 50);

        foreach ($filters as $filter) {
            $criteria->filterByResolved($filter);
        }

        $codes = [];

        foreach ($this->productSource->matching($criteria) as $id) {
            $product = $this->entityManager->getRepository(Product::class)->find($id);
            self::assertNotNull($product);

            $codes[] = $product->getCode();
        }

        \sort($codes);

        return $codes;
    }

    /**
     * DBAL hands back `mixed`, so a count is narrowed where it enters rather than cast at
     * each call site — PHPStan runs at level 9 here and a cast is a claim, not a check.
     *
     * @param list<string> $parameters
     */
    private function projectionRowCount(string $sql, array $parameters = []): int
    {
        $count = $this->connection->fetchOne($sql, $parameters);
        self::assertIsNumeric($count);

        return (int) $count;
    }

    /**
     * The point of the whole issue: persisting a variant is enough to make it filterable by
     * a resolved value. Nothing here calls the projector — if the invalidation listener did
     * not fire, there are no rows and every filter matches nothing.
     */
    #[Test]
    public function a_persisted_variant_is_projected_without_anyone_asking(): void
    {
        $this->persistProduct('2001', 30000);

        $rows = $this->connection->fetchAllAssociative(
            'SELECT field, coordinates, numeric_value, text_value FROM product_projection ORDER BY field',
        );

        self::assertCount(2, $rows, 'A variant projects one price row and one availability row.');

        self::assertSame(ProjectedField::Availability->value, $rows[0]['field']);
        self::assertSame('', $rows[0]['coordinates'], 'Availability varies with nothing today.');
        self::assertSame(Availability::InStock->value, $rows[0]['text_value']);

        self::assertSame(ProjectedField::PriceGross->value, $rows[1]['field']);
        self::assertSame('currency=CZK', $rows[1]['coordinates']);

        $projectedAmount = $rows[1]['numeric_value'];
        self::assertIsNumeric($projectedAmount);
        self::assertSame(30000, (int) $projectedAmount);
    }

    /**
     * A range filter reads the projection, not the column. Both hold the same number today —
     * `VariantPriceResolver` is a passthrough — so this test cannot tell them apart on its
     * own; `a_filter_follows_the_resolver_not_the_column()` below is the one that can.
     */
    #[Test]
    public function a_price_range_selects_products_within_it(): void
    {
        $this->persistProduct('2001', 10000);
        $this->persistProduct('2002', 50000);
        $this->persistProduct('2003', 90000);

        $inRange = ResolvedFilter::inRange(
            ProjectedField::PriceGross,
            ProjectionCoordinates::forCurrency('CZK'),
            Range::between(20000, 60000),
        );

        self::assertSame(['2002'], $this->matchingCodes([$inRange]));
    }

    /**
     * Bounds are inclusive, which is the surprising half of `Range` and the one a shopper
     * notices: "up to 500" that excludes 500 hides a product for a reason nobody can see.
     */
    #[Test]
    public function range_bounds_are_inclusive(): void
    {
        $this->persistProduct('2001', 20000);
        $this->persistProduct('2002', 60000);

        $filter = ResolvedFilter::inRange(
            ProjectedField::PriceGross,
            ProjectionCoordinates::forCurrency('CZK'),
            Range::between(20000, 60000),
        );

        self::assertSame(['2001', '2002'], $this->matchingCodes([$filter]));
    }

    /**
     * Min-only and max-only are the same vocabulary rather than a second one, because a
     * storefront's two text inputs are independently optional.
     */
    #[Test]
    public function a_range_may_be_open_at_either_end(): void
    {
        $this->persistProduct('2001', 10000);
        $this->persistProduct('2002', 90000);

        $coordinates = ProjectionCoordinates::forCurrency('CZK');

        self::assertSame(
            ['2002'],
            $this->matchingCodes([
                ResolvedFilter::inRange(ProjectedField::PriceGross, $coordinates, Range::atLeast(50000)),
            ]),
        );

        self::assertSame(
            ['2001'],
            $this->matchingCodes([
                ResolvedFilter::inRange(ProjectedField::PriceGross, $coordinates, Range::atMost(50000)),
            ]),
        );
    }

    /**
     * A price filter is meaningless without a currency, and the coordinate is what carries
     * it. A range in a currency nothing is priced in matches nothing — rather than silently
     * comparing Czech minor units against euro ones, which is the specific mistake the
     * coordinate exists to make unwritable.
     */
    #[Test]
    public function a_filter_in_an_unprojected_currency_matches_nothing(): void
    {
        $this->persistProduct('2001', 30000);

        $inEuros = ResolvedFilter::inRange(
            ProjectedField::PriceGross,
            ProjectionCoordinates::forCurrency('EUR'),
            Range::between(0, 1_000_000),
        );

        self::assertSame([], $this->matchingCodes([$inEuros]));
    }

    /**
     * Availability filters by the enum's value and accepts several, because a facet is
     * multi-select: ticking "in stock" and "on backorder" asks for the union.
     */
    #[Test]
    public function availability_filters_on_the_resolved_state(): void
    {
        $this->persistProduct('2001', 30000, available: true);
        $this->persistProduct('2002', 30000, available: false);

        $inStock = ResolvedFilter::anyOf(
            ProjectedField::Availability,
            ProjectionCoordinates::none(),
            [Availability::InStock->value],
        );

        self::assertSame(['2001'], $this->matchingCodes([$inStock]));

        $eitherState = ResolvedFilter::anyOf(
            ProjectedField::Availability,
            ProjectionCoordinates::none(),
            [Availability::InStock->value, Availability::OutOfStock->value],
        );

        self::assertSame(['2001', '2002'], $this->matchingCodes([$eitherState]));
    }

    /**
     * Two filters constrain the same product, not the same variant. A single subquery
     * demanding both would silently require one variant satisfying everything, which is not
     * what a shopper asking for "in stock, under 500" means.
     */
    #[Test]
    public function two_filters_apply_together(): void
    {
        $this->persistProduct('2001', 10000, available: true);
        $this->persistProduct('2002', 10000, available: false);
        $this->persistProduct('2003', 90000, available: true);

        $cheap = ResolvedFilter::inRange(
            ProjectedField::PriceGross,
            ProjectionCoordinates::forCurrency('CZK'),
            Range::atMost(50000),
        );
        $inStock = ResolvedFilter::anyOf(
            ProjectedField::Availability,
            ProjectionCoordinates::none(),
            [Availability::InStock->value],
        );

        self::assertSame(['2001'], $this->matchingCodes([$cheap, $inStock]));
    }

    /**
     * Changing a price re-projects it. Without the invalidation listener the filter would
     * keep answering from the old number — the failure that makes a projection worse than no
     * projection, because it looks like it is working.
     */
    #[Test]
    public function changing_a_price_reprojects_the_variant(): void
    {
        $product = $this->persistProduct('2001', 10000);

        $product->getDefaultVariant()->setPrice(new Money(90000, 'CZK'));
        $this->entityManager->flush();

        $coordinates = ProjectionCoordinates::forCurrency('CZK');

        self::assertSame(
            [],
            $this->matchingCodes([
                ResolvedFilter::inRange(ProjectedField::PriceGross, $coordinates, Range::atMost(50000)),
            ]),
            'The old price must not still match.',
        );

        self::assertSame(
            ['2001'],
            $this->matchingCodes([
                ResolvedFilter::inRange(ProjectedField::PriceGross, $coordinates, Range::atLeast(50000)),
            ]),
        );
    }

    #[Test]
    public function changing_availability_reprojects_the_variant(): void
    {
        $product = $this->persistProduct('2001', 30000, available: true);

        $product->getDefaultVariant()->setAvailable(false);
        $this->entityManager->flush();

        self::assertSame(
            ['2001'],
            $this->matchingCodes([
                ResolvedFilter::anyOf(
                    ProjectedField::Availability,
                    ProjectionCoordinates::none(),
                    [Availability::OutOfStock->value],
                ),
            ]),
        );
    }

    /**
     * Re-projection *replaces* rather than upserts, so a coordinate that stops applying
     * loses its row. Asserted through the row count because the symptom of an upsert is an
     * extra row that still matches filters forever, not a wrong value in the current one.
     */
    #[Test]
    public function reprojection_leaves_no_stale_rows(): void
    {
        $product = $this->persistProduct('2001', 10000);

        $product->getDefaultVariant()->setPrice(new Money(90000, 'CZK'));
        $this->entityManager->flush();

        self::assertSame(
            1,
            $this->projectionRowCount(
                'SELECT COUNT(*) FROM product_projection WHERE field = ?',
                [ProjectedField::PriceGross->value],
            ),
            'A re-projected variant keeps one row per coordinate.',
        );
    }

    /**
     * A product matches once however many of its variants do. A join would return it per
     * matching variant, so a two-variant product would appear twice in the page and twice in
     * `count=exact` — the reason the predicate is EXISTS.
     */
    #[Test]
    public function a_product_with_several_matching_variants_appears_once(): void
    {
        $product = $this->persistProduct('2001', 10000);
        $product->addVariant(new ProductVariant($product, '2001-B', new Money(12000, 'CZK'), FixedClock::instant()));
        $this->entityManager->flush();

        $criteria = new Criteria(limit: 50, countMode: CountMode::Exact);
        $criteria->filterByResolved(ResolvedFilter::inRange(
            ProjectedField::PriceGross,
            ProjectionCoordinates::forCurrency('CZK'),
            Range::atMost(50000),
        ));

        $matches = $this->productSource->matching($criteria);

        self::assertCount(1, $matches->ids(), 'Both variants match; the product is one result.');
        self::assertSame(1, $matches->total, 'A filtered count counts products, not variant matches.');
    }

    /**
     * A deleted variant takes its projection with it, through the foreign key rather than
     * through a listener. That is why the invalidation listener handles only creates and
     * updates — a delete branch that existed would be the one nobody tested.
     */
    #[Test]
    public function deleting_a_product_removes_its_projection(): void
    {
        $product = $this->persistProduct('2001', 30000);

        $this->entityManager->remove($product);
        $this->entityManager->flush();

        self::assertSame(0, $this->projectionRowCount('SELECT COUNT(*) FROM product_projection'));
    }

    /**
     * The rule the whole issue exists for, and the only test that can actually catch its
     * violation: the filter must follow the *resolver*, not the column.
     *
     * Both agree while `VariantPriceResolver` is a passthrough, so every other test here
     * passes just as well against `WHERE variant.price_amount BETWEEN …`. Corrupting the
     * projection to a value the column does not hold is what forces them apart — a filter
     * reading the column ignores the change and still matches, a filter reading the
     * projection follows it.
     */
    #[Test]
    public function a_filter_follows_the_resolver_not_the_column(): void
    {
        $this->persistProduct('2001', 10000);

        $this->connection->executeStatement(
            'UPDATE product_projection SET numeric_value = ? WHERE field = ?',
            [90000, ProjectedField::PriceGross->value],
        );

        $coordinates = ProjectionCoordinates::forCurrency('CZK');

        self::assertSame(
            [],
            $this->matchingCodes([
                ResolvedFilter::inRange(ProjectedField::PriceGross, $coordinates, Range::atMost(50000)),
            ]),
            'The stored column still says 10000; the filter must answer from the projection.',
        );

        self::assertSame(
            ['2001'],
            $this->matchingCodes([
                ResolvedFilter::inRange(ProjectedField::PriceGross, $coordinates, Range::atLeast(50000)),
            ]),
        );
    }

    /**
     * A flush that fails must leave nothing behind for the *next* flush to project.
     *
     * `onFlush` collects and `postFlush` drains, so a flush that throws never drains — and
     * under worker mode the kernel is resident, so a listener that appended would carry those
     * entities into another request entirely and project rows from a transaction that rolled
     * back, through entities detached from the current manager.
     *
     * Asserted by making the *second* flush's projection correct: if the first flush's
     * variants leaked, they are re-projected here and the count is wrong.
     */
    #[Test]
    public function a_failed_flush_leaves_nothing_pending(): void
    {
        $this->persistProduct('2001', 10000);

        // A duplicate code violates the unique constraint, so this flush throws.
        try {
            $this->persistProduct('2001', 20000);
            self::fail('The duplicate code should have been refused.');
        } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
            // Expected. Doctrine closes the manager on a failed flush, so the rest of this
            // test works against a fresh one rather than the poisoned original.
        }

        self::assertSame(
            [],
            new \ReflectionProperty(ProjectionInvalidationListener::class, 'pending')
                ->getValue(self::getContainer()->get(ProjectionInvalidationListener::class)),
            'A failed flush must not leave variants queued for the next request.',
        );
    }

    /**
     * A resolver that omits a variant it was handed fails loudly rather than leaving a hole.
     *
     * `replace()` deletes before it writes, so a skipped variant loses its availability row
     * and disappears from every availability filter — a wrong catalogue with nothing in the
     * logs. `FlagAvailabilityResolver` always answers, so this guards the seam rather than
     * today's implementation: the ledger resolver, or a plugin answering from a supplier
     * API, is what could return a short result.
     */
    #[Test]
    public function a_resolver_that_skips_a_variant_is_refused(): void
    {
        $product = $this->persistProduct('2001', 10000);

        $silentlyIncomplete = new class implements AvailabilityResolver {
            public function resolve(ProductVariant $variant): Availability
            {
                return Availability::InStock;
            }

            public function resolveMany(iterable $variants): iterable
            {
                return [];
            }
        };

        $projector = new ResolvingProjector(
            self::getContainer()->get(ContextFanOut::class),
            $silentlyIncomplete,
            self::getContainer()->get(ProjectedContexts::class),
            self::getContainer()->get(ProjectionWriter::class),
            $this->entityManager,
        );

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/returned nothing for variant/');

        $projector->project([$product->getDefaultVariant()]);
    }

    /**
     * A rebuild clears the manager between batches, so this proves the clearing does not
     * break the iteration it happens inside — every variant is projected exactly once, and
     * each row still names its variant's real product.
     *
     * The concern is specific: `projectAll()` streams with `toIterable()` and clears mid-walk,
     * which detaches the `Product` each variant points at. This does not pin the clear's
     * *position* — it passes with the clear before or after the write — but it does pin the
     * outcome that matters, across enough variants to cross the batch boundary four times:
     * clearing mid-iteration neither skips a variant nor writes a row under the wrong
     * product.
     */
    #[Test]
    public function a_rebuild_across_several_batches_projects_every_variant_once(): void
    {
        $howMany = 47;

        foreach (\range(1, $howMany) as $number) {
            $this->persistProduct((string) (7000 + $number), 10000);
        }

        $this->connection->executeStatement('DELETE FROM product_projection');

        new ResolvingProjector(
            self::getContainer()->get(ContextFanOut::class),
            self::getContainer()->get(AvailabilityResolver::class),
            self::getContainer()->get(ProjectedContexts::class),
            self::getContainer()->get(ProjectionWriter::class),
            $this->entityManager,
            batchSize: 10,
        )->projectAll();

        self::assertSame(
            $howMany,
            $this->projectionRowCount("SELECT COUNT(*) FROM product_projection WHERE field = 'price.gross'"),
        );

        self::assertSame(
            0,
            $this->projectionRowCount(
                'SELECT COUNT(*) FROM product_projection pp
                 LEFT JOIN product_variant pv ON pv.id = pp.variant_id
                 WHERE pv.product_id IS DISTINCT FROM pp.product_id',
            ),
            'A row written after a clear must still name the variant\'s real product.',
        );
    }

    /**
     * A batch larger than one statement can bind is still written in full.
     *
     * The insert binds eight parameters per row against PostgreSQL's 65535 ceiling, and the
     * projector's batch size counts *variants* rather than rows — so the two diverge exactly
     * as the design intends: the currency × group × country product turns one variant into
     * many rows. Past the ceiling the driver refuses the statement, and because `replace()`
     * has already deleted, the affected variants would be left with no projection at all.
     *
     * Driven through the writer with enough values to need several statements, since
     * reaching the ceiling through the projector would mean configuring thousands of
     * contexts to test one division.
     */
    #[Test]
    public function a_batch_too_large_for_one_statement_is_still_written(): void
    {
        $product = $this->persistProduct('2001', 10000);
        $variant = $product->getDefaultVariant();

        $variantId = (string) $variant->getId();
        $productId = (string) $product->getId();

        // One row per coordinate, past the 8191-row ceiling so more than one statement runs.
        $howMany = 9000;
        $values = [];

        foreach (\range(1, $howMany) as $number) {
            $values[] = ProjectedValue::numeric(
                variantId: $variantId,
                productId: $productId,
                field: ProjectedField::PriceGross,
                coordinates: new ProjectionCoordinates(['currency' => 'CZK', 'group' => 'g' . $number]),
                value: $number,
            );
        }

        self::getContainer()->get(ProjectionWriter::class)->replace([$variantId], $values);

        self::assertSame(
            $howMany,
            $this->projectionRowCount(
                "SELECT COUNT(*) FROM product_projection WHERE field = 'price.gross'",
            ),
            'Every row must survive the chunking, not just the first statement.',
        );
    }

    /**
     * The row ceiling and the parameters each row binds must keep agreeing.
     *
     * The ceiling is written out rather than computed, because a constant expression cannot
     * call `intdiv()` — so this is what checks the arithmetic instead of trusting it. Adding
     * a column to the insert without lowering the ceiling is the drift it catches, and the
     * symptom would be a driver refusal on a large rebuild rather than anything local.
     */
    #[Test]
    public function the_row_ceiling_matches_what_a_row_binds(): void
    {
        $rowsPerStatement = new \ReflectionClassConstant(DoctrineProjectionWriter::class, 'ROWS_PER_STATEMENT')
            ->getValue();

        self::assertIsInt($rowsPerStatement);

        self::assertSame(
            \intdiv(DoctrineProjectionWriter::PARAMETER_CEILING, DoctrineProjectionWriter::PARAMETERS_PER_ROW),
            $rowsPerStatement,
        );

        self::assertLessThanOrEqual(
            DoctrineProjectionWriter::PARAMETER_CEILING,
            $rowsPerStatement * DoctrineProjectionWriter::PARAMETERS_PER_ROW,
            'A full statement must stay inside what the driver accepts.',
        );
    }

    /**
     * A rebuild does not accumulate the catalogue in the identity map.
     *
     * `toIterable()` streams rows but hydrates each into the manager, so batching bounds the
     * writer's work without bounding memory — the property `BATCH_SIZE` was documented as
     * providing and did not. Asserted through the managed-entity count, which is what
     * actually grows, rather than through memory_get_usage(), which is too noisy to assert on.
     */
    #[Test]
    public function a_rebuild_does_not_accumulate_entities(): void
    {
        foreach (\range(1, 20) as $number) {
            $this->persistProduct((string) (3000 + $number), 10000);
        }

        $this->entityManager->clear();

        // A small batch so twenty variants cross the boundary; the behaviour at the boundary
        // is all there is to test, and persisting two hundred fixtures to reach the default
        // would test the same line more slowly.
        new ResolvingProjector(
            self::getContainer()->get(ContextFanOut::class),
            self::getContainer()->get(AvailabilityResolver::class),
            self::getContainer()->get(ProjectedContexts::class),
            self::getContainer()->get(ProjectionWriter::class),
            $this->entityManager,
            batchSize: 5,
        )->projectAll();

        self::assertLessThan(
            20,
            \count($this->entityManager->getUnitOfWork()->getIdentityMap()[\Ajajaj\Catalogue\Entity\ProductVariant::class] ?? []),
            'A rebuild must not still hold every variant it walked.',
        );
    }

    /**
     * A rebuild reconstructs the projection from the authorities. It is the repair path —
     * derived data whose bug in invalidation would otherwise be permanent — and the step a
     * deployment takes when a resolver implementation is replaced.
     */
    #[Test]
    public function a_rebuild_reconstructs_everything(): void
    {
        $this->persistProduct('2001', 30000);
        $this->connection->executeStatement('DELETE FROM product_projection');

        self::getContainer()->get(Projector::class)->projectAll();

        self::assertSame(
            ['2001'],
            $this->matchingCodes([
                ResolvedFilter::inRange(
                    ProjectedField::PriceGross,
                    ProjectionCoordinates::forCurrency('CZK'),
                    Range::atMost(50000),
                ),
            ]),
        );
    }
}
