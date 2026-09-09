<?php

declare(strict_types=1);

namespace Ajajaj\Migrations;

/**
 * Applies, replays and generates migrations.
 *
 * The engine this project targets is PostgreSQL, and `nextras/migrations` drives it well;
 * this exists because that runner ships drivers for `mysql` and `pgsql` only, and its
 * bundle resolves the driver against a compile-time map holding just those two. The driver
 * is not about anyone's migrations — it is how the runner creates and locks its *own*
 * bookkeeping table — so an engine outside that map cannot apply a single migration until
 * someone implements one, whatever their SQL looks like.
 *
 * So this is the seam rather than a replacement: {@see NextrasMigrationRunner} stays the
 * default and the recommendation, and a port supplies its own implementation and repoints
 * `ajajaj.migrations.runner`.
 *
 * A port hand-writes far less of its migration set than it used to: a structural migration
 * declares what it changes and the connected platform spells it ({@see SchemaMigration}), so
 * one file serves every engine DBAL supports. What is left is the frozen `.sql` history,
 * which is immutable, and the data migrations, which are engine-bound by nature.
 */
interface MigrationRunner
{
    /**
     * Applies whatever has not run yet, leaving existing data alone.
     */
    public function continue(): void;

    /**
     * Drops the schema and replays every migration onto it.
     *
     * The path `tests/bootstrap.php` and `make init-test` take, so the suite exercises the
     * same migrations a deploy will: one that works only against a freshly generated schema
     * is one that fails in production, and only replaying them here catches that.
     */
    public function reset(): void;

    /**
     * Writes a migration holding the difference between the entities and the current schema.
     *
     * Returns the path written, so a caller can read it back — an empty file means the
     * migrations already describe every entity change, which is what
     * `make check-missing-migrations` asserts.
     *
     * The database must already be fully migrated, or the diff describes the gap to whatever
     * the database happens to hold rather than the gap to the migrations.
     */
    public function diff(string $group, string $label): string;
}
