<?php

declare(strict_types=1);

namespace Ajajaj\Migrations;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Sequence;
use Doctrine\DBAL\Schema\Table;

/**
 * The schema a migration changes, together with the platform it will be rendered for.
 *
 * The platform travels with the schema because some schema objects are not universal, and a
 * migration has to be able to ask.
 *
 * **Asking is the only protection there is, which is why this refuses rather than documents.**
 * The obvious assumption is that DBAL throws on an object the platform lacks; it does, but only
 * from `Schema::toSql()`. The renderer uses `AbstractPlatform::getAlterSchemaSQL()`, which
 * wraps every sequence branch in `if ($this->supportsSequences())` and therefore drops the
 * object **silently** — measured on `MariaDBPlatform`, which returns zero statements where
 * `toSql()` throws `NotSupported`.
 *
 * A silent drop is the worst available outcome: the migration is recorded as executed, the
 * database is missing something the mapping expects, and `doctrine:schema:validate` then fails
 * on every port — the exact noise declaring the code sequences removed. So
 * {@see createSequence()} refuses on a platform that has none, turning a silent omission into
 * a named failure at the moment the migration declares it.
 */
readonly class PlatformSchema
{
    public function __construct(
        private Schema $schema,
        private AbstractPlatform $platform,
    ) {}

    public function createTable(string $name): Table
    {
        return $this->schema->createTable($name);
    }

    public function getTable(string $name): Table
    {
        return $this->schema->getTable($name);
    }

    public function hasTable(string $name): bool
    {
        return $this->schema->hasTable($name);
    }

    public function dropTable(string $name): void
    {
        $this->schema->dropTable($name);
    }

    /**
     * Whether DBAL's platform can render sequences. That is not whether the engine has them:
     * it says yes for PostgreSQL, Oracle and SQL Server and no for MySQL, which has none, and for
     * MariaDB, which has them. A port there cannot declare one in a rendered migration.
     *
     * A migration serving both engines branches on this; one declaring a sequence
     * unconditionally is refused by {@see createSequence()} rather than silently ignored.
     */
    public function supportsSequences(): bool
    {
        return $this->platform->supportsSequences();
    }

    /**
     * @throws Exceptions\SequencesNotSupported when the platform has none — see the class
     *                                          docblock for why this cannot be left to DBAL
     */
    public function createSequence(string $name): Sequence
    {
        if (!$this->platform->supportsSequences()) {
            throw new Exceptions\SequencesNotSupported($name, $this->platform);
        }

        return $this->schema->createSequence($name);
    }

    public function hasSequence(string $name): bool
    {
        return $this->schema->hasSequence($name);
    }

    /**
     * @throws Exceptions\SequencesNotSupported when the platform has none
     */
    public function dropSequence(string $name): void
    {
        // Guarded like createSequence(), because getAlterSchemaSQL() puts created, altered and
        // dropped sequences inside one `if supportsSequences()` — so a drop is omitted just as
        // quietly, and the migration is recorded as executed having left the object in place.
        if (!$this->platform->supportsSequences()) {
            throw new Exceptions\SequencesNotSupported($name, $this->platform);
        }

        $this->schema->dropSequence($name);
    }
}
