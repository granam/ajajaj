<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Entity;

use Ajajaj\Catalogue\Entity\Money;
use Ajajaj\Catalogue\Entity\Product;
use Ajajaj\Catalogue\Entity\ProductTranslation;
use Ajajaj\Catalogue\Entity\ProductVariant;
use Ajajaj\Tests\FixedClock;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class ProductValidationTest extends KernelTestCase
{
    private function validator(): ValidatorInterface
    {
        return self::getContainer()->get(ValidatorInterface::class);
    }

    /**
     * Every uniqueness rule the database holds must also be stated in PHP.
     *
     * A rule enforced only by PostgreSQL is a 500 waiting for its first client: the driver
     * answers SQLSTATE[23505], which reaches the API as an unexpected exception rather than as
     * a named field with a message a merchant can act on. That is what `Product::$code` has
     * always carried a UniqueEntity for — and the translation's two indexes did not, so a
     * duplicate slug was exactly that 500 until a write endpoint existed to find it.
     *
     * Read from the mapping rather than listed here, so an index added tomorrow fails this
     * test instead of shipping unguarded.
     *
     * @return iterable<string, array{class-string}>
     */
    public static function entitiesWithUniqueConstraints(): iterable
    {
        yield 'product' => [Product::class];
        yield 'variant' => [ProductVariant::class];
        yield 'translation' => [ProductTranslation::class];
    }

    /**
     * @param class-string $entity
     */
    #[Test]
    #[DataProvider('entitiesWithUniqueConstraints')]
    public function every_unique_index_is_also_validated_in_php(string $entity): void
    {
        self::bootKernel();

        $metadata = self::getContainer()->get(EntityManagerInterface::class)->getClassMetadata($entity);

        $indexed = [];

        foreach ($metadata->table['uniqueConstraints'] ?? [] as $constraint) {
            \sort($constraint['columns']);
            $indexed[] = $constraint['columns'];
        }

        foreach ($metadata->fieldMappings as $field) {
            // The generated primary key is exempt: nothing supplies it, so no request can
            // collide with one.
            if (($field->unique ?? false) && $field->fieldName !== 'id') {
                $indexed[] = [$field->columnName];
            }
        }

        if ($indexed === []) {
            self::markTestSkipped(\sprintf('%s declares no unique index.', $entity));
        }

        $validated = [];

        foreach (new \ReflectionClass($entity)->getAttributes(UniqueEntity::class) as $attribute) {
            $fields = (array) ($attribute->newInstance()->fields);
            $columns = \array_map(
                static fn(string $field): string => $metadata->hasField($field)
                    ? $metadata->getColumnName($field)
                    : $metadata->getSingleAssociationJoinColumnName($field),
                $fields,
            );

            \sort($columns);
            $validated[] = $columns;
        }

        foreach ($indexed as $columns) {
            self::assertContains($columns, $validated, \sprintf(
                '%s has a unique index on (%s) that no UniqueEntity validates, so a collision '
                . 'reaches the driver and surfaces as a 500 rather than a named field.',
                $entity,
                \implode(', ', $columns),
            ));
        }
    }

    #[Test]
    public function a_well_formed_product_has_nothing_to_complain_about(): void
    {
        self::bootKernel();

        $product = new Product('1560', new Money(47000, 'CZK'), FixedClock::instant());
        $product->translate('cs', 'Kolagenový krém', 'kolagenovy-krem');

        self::assertCount(0, $this->validator()->validate($product));
    }

    /**
     * The case that made this necessary: the code sequence counts on its own and never
     * looks at the table, so a generated value can land on one an import already used.
     * Caught here it is a named field with a message; left to the index it is
     * SQLSTATE[23505] from the driver, which an admin cannot act on.
     */
    #[Test]
    public function it_reports_a_duplicate_code_as_a_validation_error_not_a_database_error(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $existing = new Product('1560', new Money(47000, 'CZK'), FixedClock::instant());
        $entityManager->persist($existing);
        $entityManager->flush();

        $duplicate = new Product('1560', new Money(9900, 'CZK'), FixedClock::instant());

        $violations = $this->validator()->validate($duplicate);

        self::assertGreaterThan(0, \count($violations));
        self::assertStringContainsString('already exists', (string) $violations->get(0)->getMessage());
    }

    #[Test]
    #[DataProvider('provideUnacceptableCodes')]
    public function it_rejects_a_code_that_would_break_a_url_or_a_csv(string $code): void
    {
        self::bootKernel();

        $product = new Product($code, new Money(47000, 'CZK'), FixedClock::instant());

        self::assertGreaterThan(0, \count($this->validator()->validate($product)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideUnacceptableCodes(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace' => ['16 24'];
        yield 'slash' => ['16/24'];
        yield 'comma' => ['16,24'];
        yield 'too long' => [\str_repeat('x', 65)];
    }

    /**
     * Deliberately permissive: codes arrive from suppliers and other systems, and
     * rejecting a format we merely dislike would block an import for no benefit.
     */
    #[Test]
    #[DataProvider('provideAcceptableCodes')]
    public function it_accepts_the_shapes_real_suppliers_use(string $code): void
    {
        self::bootKernel();

        $product = new Product($code, new Money(47000, 'CZK'), FixedClock::instant());
        $product->translate('cs', 'Název', 'nazev');

        self::assertCount(0, $this->validator()->validate($product));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAcceptableCodes(): iterable
    {
        yield 'numeric' => ['1560'];
        yield 'generated' => ['000001'];
        yield 'hyphenated' => ['ACME-50ML'];
        yield 'underscored' => ['ACME_VITAL'];
    }

    #[Test]
    public function it_rejects_a_slug_that_is_not_url_shaped(): void
    {
        self::bootKernel();

        $product = new Product('1560', new Money(47000, 'CZK'), FixedClock::instant());
        $product->translate('cs', 'Kolagenový krém', 'Kolagenový Krém');

        self::assertGreaterThan(0, \count($this->validator()->validate($product)));
    }
}
