<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Migrations;

use Ajajaj\Migrations\Exceptions\SequencesNotSupported;
use Ajajaj\Migrations\PlatformSchema;
use Ajajaj\Migrations\SchemaMigration;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Comparator;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * One migration, two engines, different statements — the property the whole design rests on.
 *
 * These need no database: a {@see Schema} is engine-neutral and a platform renders it on
 * demand, which is exactly why a migration can state its change once. That is also what makes
 * the assertions worth making here rather than only in the harness — a port's engine is not
 * running on this machine, and the rendering is what a port inherits.
 */
class SchemaMigrationRenderingTest extends TestCase
{
    /**
     * The three spellings the frozen `.sql` files hardcode, and the reason a `.sql` migration
     * cannot serve two engines. Each of these is a difference a port would otherwise have had
     * to hand-write, once per migration, forever.
     */
    #[Test]
    public function one_migration_renders_the_dialect_of_each_platform(): void
    {
        $migration = new class implements SchemaMigration {
            public function changeSchema(PlatformSchema $schema): void
            {
                $table = $schema->getTable('product');
                $table->addColumn('is_featured', Types::BOOLEAN, ['default' => false]);
                $table->addColumn('published_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
                $table->addColumn('notes', Types::TEXT, ['notnull' => false]);
            }
        };

        $postgres = self::render($migration, new PostgreSQLPlatform());
        $mariadb = self::render($migration, new MariaDBPlatform());

        self::assertStringContainsString('is_featured BOOLEAN DEFAULT false NOT NULL', $postgres);
        self::assertStringContainsString('published_at TIMESTAMP(0) WITHOUT TIME ZONE', $postgres);
        self::assertStringContainsString('notes TEXT', $postgres);

        self::assertStringContainsString('is_featured TINYINT DEFAULT 0 NOT NULL', $mariadb);
        self::assertStringContainsString('published_at DATETIME', $mariadb);
        self::assertStringContainsString('notes LONGTEXT', $mariadb);

        self::assertNotSame(
            $postgres,
            $mariadb,
            'If these ever match, the rendering has stopped being platform-specific and the '
            . 'whole mechanism is buying nothing.',
        );
    }

    /**
     * The committed migration, rendered for an engine this project does not run.
     *
     * Pinning the real file rather than a fixture is what makes this a regression test for the
     * thing that actually ships: a migration that quietly became PostgreSQL-only would pass
     * every other test in the suite, because every other test runs on PostgreSQL.
     */
    #[Test]
    public function the_committed_rendered_migration_serves_both_engines(): void
    {
        $migration = require \dirname(__DIR__, 2)
            . '/migrations/structures/2026-09-09-161500-product-created-at-index.schema.php';

        self::assertInstanceOf(SchemaMigration::class, $migration);

        foreach ([new PostgreSQLPlatform(), new MariaDBPlatform()] as $platform) {
            self::assertStringContainsString(
                'INDEX idx_product_created_at',
                self::render($migration, $platform),
                $platform::class . ' renders the index.',
            );
        }
    }

    /**
     * A migration receives the schema the database *actually has*, so declaring an object that
     * is already there has to be a no-op rather than a throw.
     *
     * The case is not hypothetical and is not the re-run one — nextras never replays a
     * recorded migration. It is the *first* run against a database that already carries the
     * object, which is precisely what a port migrates: DBAL answers `IndexAlreadyExists`
     * rather than merging, so a migration that did not ask would abort a port's very first
     * migration with an error about an index it had just been asked to create.
     */
    #[Test]
    public function declaring_something_the_schema_already_has_renders_nothing(): void
    {
        $migration = require \dirname(__DIR__, 2)
            . '/migrations/structures/2026-09-09-161500-product-created-at-index.schema.php';

        $platform = new PostgreSQLPlatform();

        $before = new Schema();
        $product = $before->createTable('product');
        $product->addColumn('id', Types::GUID);
        $product->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $product->addIndex(['created_at'], 'idx_product_created_at');

        $after = clone $before;
        $migration->changeSchema(new PlatformSchema($after, $platform));

        $difference = new Comparator($platform)->compareSchemas($before, $after);

        self::assertSame([], $platform->getAlterSchemaSQL($difference));
    }

    /**
     * DBAL drops an unsupported object **silently** on the path the renderer actually takes,
     * which is the opposite of what its API suggests and the reason PlatformSchema refuses.
     *
     * `Schema::toSql()` throws `NotSupported`; `AbstractPlatform::getAlterSchemaSQL()` wraps
     * every sequence branch in `if supportsSequences()` and returns nothing. An earlier version
     * of this test asserted the throwing method — which the renderer never calls — so it passed
     * while production did the opposite. Pinning the *quiet* behaviour is what stops that
     * happening again, and it is why the guard below cannot be left to the library.
     */
    #[Test]
    public function dbal_drops_an_unsupported_object_without_a_word(): void
    {
        $before = new Schema();
        $before->createTable('product')->addColumn('id', Types::GUID);

        $after = clone $before;
        $after->createSequence('product_code_seq');

        foreach ([[new PostgreSQLPlatform(), 1], [new MariaDBPlatform(), 0]] as [$platform, $expected]) {
            $difference = new Comparator($platform)->compareSchemas($before, $after);

            self::assertCount(
                $expected,
                $platform->getAlterSchemaSQL($difference),
                $platform::class . ' renders the sequence, or drops it in silence.',
            );
        }
    }

    /**
     * So the schema a migration is handed refuses it instead, turning a silent omission into a
     * named failure at the moment the migration declares it.
     *
     * Without this, a migration declaring a sequence on MariaDB renders zero statements, the
     * runner records it as executed, and the database is left missing an object the mapping
     * expects — with `doctrine:schema:validate` failing on every port afterwards.
     */
    #[Test]
    public function declaring_a_sequence_where_the_platform_has_none_is_refused(): void
    {
        $schema = new PlatformSchema(new Schema(), new MariaDBPlatform());

        $this->expectException(SequencesNotSupported::class);
        $schema->createSequence('product_code_seq');
    }

    /**
     * Dropping one is guarded the same way, because `getAlterSchemaSQL()` puts created, altered
     * and dropped sequences inside a single `if supportsSequences()` — an unguarded drop is
     * omitted just as quietly, leaving the object in place and the migration recorded as done.
     */
    #[Test]
    public function dropping_a_sequence_where_the_platform_has_none_is_refused(): void
    {
        $schema = new PlatformSchema(new Schema(), new MariaDBPlatform());

        $this->expectException(SequencesNotSupported::class);
        $schema->dropSequence('product_code_seq');
    }

    /**
     * An empty render is not an error, and this pins the reason — it is a regression test for a
     * fix that broke the very case the design mandates.
     *
     * Refusing zero statements looks right: it is what `SqlHandler` does for an empty file, and
     * it stops a migration being recorded as executed having done nothing. But a rendered
     * migration produces none whenever its guard is satisfied, which is the normal case on the
     * database a port migrates first — so the refusal aborted correct migrations. The two are
     * indistinguishable at runtime: both leave the schema untouched, as this asserts, so no
     * check at that point can separate them.
     */
    #[Test]
    public function a_satisfied_guard_and_an_empty_migration_cannot_be_told_apart(): void
    {
        $platform = new PostgreSQLPlatform();

        $declaresNothing = new class implements SchemaMigration {
            public function changeSchema(PlatformSchema $schema): void {}
        };

        $guardSatisfied = require \dirname(__DIR__, 2)
            . '/migrations/structures/2026-09-09-161500-product-created-at-index.schema.php';

        foreach ([$declaresNothing, $guardSatisfied] as $migration) {
            $before = new Schema();
            $product = $before->createTable('product');
            $product->addColumn('id', Types::GUID);
            $product->addColumn('created_at', Types::DATETIME_IMMUTABLE);
            $product->addIndex(['created_at'], 'idx_product_created_at');

            $after = clone $before;
            $migration->changeSchema(new PlatformSchema($after, $platform));

            self::assertEquals($before, $after, 'Neither touches the schema, so neither can be refused.');
            self::assertSame([], $platform->getAlterSchemaSQL(
                new Comparator($platform)->compareSchemas($before, $after),
            ));
        }
    }

    /**
     * So a migration asks before declaring one, which is how a port on a sequence-less engine
     * runs the same file: it replaces the code generator with something needing no sequence,
     * and therefore has none to declare.
     */
    #[Test]
    public function a_migration_can_ask_whether_the_platform_has_sequences(): void
    {
        $migration = new class implements SchemaMigration {
            public function changeSchema(PlatformSchema $schema): void
            {
                if ($schema->supportsSequences()) {
                    $schema->createSequence('product_code_seq');
                }
            }
        };

        self::assertStringContainsString(
            'CREATE SEQUENCE product_code_seq',
            self::render($migration, new PostgreSQLPlatform()),
        );
        self::assertSame(
            '',
            self::render($migration, new MariaDBPlatform()),
            'Nothing to do on an engine with no sequences, rather than a statement that throws.',
        );
    }

    /**
     * Mirrors {@see \Ajajaj\Migrations\SchemaMigrationRenderer} without a connection: the
     * difference between the schema handed in and the one left behind, rendered for one
     * platform. The renderer itself is exercised against real databases by the harness — what
     * is worth pinning here is the *rendering*, which needs no server.
     */
    private static function render(SchemaMigration $migration, AbstractPlatform $platform): string
    {
        $before = new Schema();
        $product = $before->createTable('product');
        $product->addColumn('id', Types::GUID);
        $product->addColumn('code', Types::STRING, ['length' => 64]);
        $product->addColumn('created_at', Types::DATETIME_IMMUTABLE);

        $after = clone $before;
        $migration->changeSchema(new PlatformSchema($after, $platform));

        $difference = new Comparator($platform)->compareSchemas($before, $after);

        return \implode(";\n", $platform->getAlterSchemaSQL($difference));
    }
}
