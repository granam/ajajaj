<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Catalogue\Code;

use Ajajaj\Catalogue\Code\CodeSequenceName;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Sequence;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The code sequences are created at runtime and map to no entity, so Doctrine used to call
 * each one an orphan and offer to drop it — failing `doctrine:schema:validate` on every
 * database that had ever created a product, which is every real one. Executing that drop
 * stops product creation dead, so the tooling was wrong rather than the database.
 *
 * These assert the two halves that keep it honest, which rot independently: Doctrine has to
 * *expect* each declared sequence, and a migration has to *build* it.
 */
final class CodeSequenceSchemaTest extends KernelTestCase
{
    /**
     * @return list<string>
     */
    private function declaredSequenceNames(): array
    {
        $declaration = self::getContainer()->get('test.ajajaj.catalogue.code_sequences.catalogue');

        return \array_map(CodeSequenceName::forPrefix(...), $declaration->codeSequencePrefixes());
    }

    /**
     * Without the schema listener this fails with the sequence absent from the expected
     * schema, which is what turned the drop into a proposed migration.
     */
    #[Test]
    public function doctrine_expects_every_declared_code_sequence(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $schema = (new SchemaTool($entityManager))
            ->getSchemaFromMetadata($entityManager->getMetadataFactory()->getAllMetadata());

        $expected = \array_map(
            static fn(object $sequence): string => $sequence->getObjectName()->toString(),
            $schema->getSequences(),
        );

        foreach ($this->declaredSequenceNames() as $name) {
            self::assertContains($name, $expected, \sprintf(
                'Sequence "%s" is declared but Doctrine does not expect it, so schema:validate will offer to drop it.',
                $name,
            ));
        }
    }

    /**
     * The other half. A declared sequence Doctrine expects but no migration creates makes
     * a correctly-migrated database report itself out of sync — the same false alarm from
     * the opposite direction.
     */
    #[Test]
    public function a_migrated_database_has_every_declared_code_sequence(): void
    {
        self::bootKernel();

        $connection = self::getContainer()->get(Connection::class);

        // introspectSequences() rather than a pg_sequences query: the assertion is about
        // the migrations, not about PostgreSQL's system catalogues, and DBAL already
        // knows how to ask each platform.
        //
        // The unqualified name, because introspection reports "public"."product_code_seq"
        // while a declaration names the sequence alone — comparing the qualified form
        // fails against a sequence that is in fact there.
        $built = \array_map(
            static fn(Sequence $sequence): string => $sequence->getObjectName()
                ->getUnqualifiedName()
                ->getValue(),
            $connection->createSchemaManager()->introspectSequences(),
        );

        foreach ($this->declaredSequenceNames() as $name) {
            self::assertContains($name, $built, \sprintf(
                'Sequence "%s" is declared but no migration builds it.',
                $name,
            ));
        }
    }
}
