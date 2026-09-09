<?php

declare(strict_types=1);

namespace Ajajaj\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Comparator;

/**
 * Renders a {@see SchemaMigration} into statements for the connected platform, and runs them.
 *
 * The difference is taken between the schema as the migration received it and the schema it
 * left behind, so a migration states an outcome rather than a delta. Reading the *current*
 * schema from the database rather than starting empty is what makes that work on a database
 * with history: a migration adding one column produces one `ALTER TABLE`, not a `CREATE TABLE`
 * for everything that already exists.
 */
readonly class SchemaMigrationRenderer
{
    public function __construct(private Connection $connection) {}

    /**
     * @return list<string> the statements, in the order they must run
     */
    public function render(SchemaMigration $migration): array
    {
        $platform = $this->connection->getDatabasePlatform();

        // introspectSchema() reads what the database currently holds, filtered by
        // doctrine.dbal.schema_filter — so the migration runner's own bookkeeping table stays
        // out of the comparison and cannot be proposed for dropping by a migration of ours.
        $before = $this->connection->createSchemaManager()->introspectSchema();
        $after = clone $before;

        $migration->changeSchema(new PlatformSchema($after, $platform));

        $difference = new Comparator($platform)->compareSchemas($before, $after);

        return $platform->getAlterSchemaSQL($difference);
    }

    /**
     * @return int the number of statements executed, which is what the migration runner records
     */
    public function apply(SchemaMigration $migration): int
    {
        $statements = $this->render($migration);

        foreach ($statements as $statement) {
            $this->connection->executeStatement($statement);
        }

        return \count($statements);
    }
}
