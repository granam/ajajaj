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
 *
 * Rendering and running are separate calls so a caller can see the statements before any of
 * them runs — which is what `ajajaj:migrations:create` needs, and what a combined method would
 * have denied it after applying half of them.
 *
 * **An empty result is not an error here, and that is deliberate.** It has two causes a
 * statement list cannot tell apart: a migration that declared nothing (a mistake), and one
 * whose guard was already satisfied — the index present, the sequence belonging to an engine
 * without them. The second is the normal case on the database a port migrates first, and both
 * leave the schema untouched, so no runtime check can separate them. Refusing here would abort
 * a correct migration; `bin/check-empty-migrations.sh` owns the mistake instead, at review
 * time, where the file rather than the run is what is being judged.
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

        // getAlterSchemaSQL() rather than Schema::toSql(): the schema read back holds the whole
        // database, so rendering it whole would emit a CREATE TABLE for every existing table.
        //
        // The two differ in another way that decides how PlatformSchema has to behave, and it
        // is the opposite of what the names suggest. `toSql()` throws NotSupported on an object
        // the platform lacks; this one wraps each sequence branch in `if supportsSequences()`
        // and so drops it **silently** — measured, not read. That is why a migration asks
        // PlatformSchema::supportsSequences() before declaring one instead of relying on a
        // throw: on this path there is no throw to rely on.
        return $platform->getAlterSchemaSQL($difference);
    }

    /**
     * @param list<string> $statements
     *
     * @return int how many ran, which is what the migration runner records
     */
    public function execute(array $statements): int
    {
        foreach ($statements as $statement) {
            $this->connection->executeStatement($statement);
        }

        return \count($statements);
    }
}
