<?php

declare(strict_types=1);

namespace Ajajaj\Migrations;

use Doctrine\DBAL\Schema\Schema;

/**
 * A structural migration that states what it changes, and lets the platform spell it.
 *
 * The alternative this replaces is a `.sql` file, which is the exact statements that will run
 * and is therefore readable, auditable — and PostgreSQL. `UUID`, `TIMESTAMP(0) WITHOUT TIME
 * ZONE` and `BOOLEAN` are spellings rather than decisions, so freezing them into a file
 * discards the one thing that makes a port cheap: the mapping already knows how to say them
 * on any engine DBAL supports.
 *
 * So a migration of this shape describes schema objects and nothing else. It is handed a
 * {@see Schema} holding what the database currently has, mutates it, and the difference is
 * rendered for whichever platform is connected — see docs/platform-rendered-migrations.md.
 *
 * **Structural only, and that boundary is the design rather than a limitation.** A row is not
 * a schema object: the `super-admin` role is inserted with `uuidv7()`, `now()` and
 * `ON CONFLICT DO NOTHING`, none of which is a dialect difference — the first is a function
 * MariaDB does not have, and the third has different semantics under its MySQL spelling. Data
 * migrations therefore stay raw SQL and stay engine-bound, in the same way
 * {@see \Ajajaj\Catalogue\Code\CodeGenerator} is.
 */
interface SchemaMigration
{
    /**
     * Adds to, or changes, the schema this migration is responsible for.
     *
     * The argument holds what the database has now, so a migration reads it to make a change
     * conditional; the runner renders the difference between what arrives and what is left.
     *
     * A platform that cannot express an object throws rather than silently omitting it —
     * `MariaDBPlatform` has no sequences, and a schema quietly missing one would build a
     * database the mapping expects more of, which is the failure `doctrine:schema:validate`
     * exists to catch. A migration whose object only some engines support asks the platform
     * first; {@see PlatformSchema} carries it for exactly that.
     *
     * **Declare conditionally, because DBAL throws rather than merges.** `addIndex()` and
     * `createTable()` answer `IndexAlreadyExists` / `TableAlreadyExists` when the schema
     * already carries the object, so a migration states its outcome — `if (!hasIndex(…))` —
     * rather than assuming it starts from nothing. Not the re-run case, which nextras'
     * bookkeeping already prevents: it is the *first* run against a database that already has
     * the object, which is exactly what a port migrates.
     */
    public function changeSchema(PlatformSchema $schema): void;
}
