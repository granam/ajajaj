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
 * migration has to be able to ask. Rendering a {@see Schema} containing a sequence through
 * `MariaDBPlatform` throws `NotSupported` — verified, not inferred — so a migration declaring
 * one unconditionally could never apply there, whatever its SQL looked like.
 *
 * That throw is worth keeping rather than swallowing: a schema silently missing an object
 * builds a database the mapping expects more of, and `doctrine:schema:validate` then fails on
 * every port — the exact noise declaring the code sequences removed. So the question is asked
 * before the object is added, not after it fails.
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
     * Whether this platform has sequences at all.
     *
     * Asked rather than assumed, because the answer decides whether a migration may declare
     * one: PostgreSQL and Oracle have them, MySQL and MariaDB do not. A port on a
     * sequence-less engine replaces {@see \Ajajaj\Catalogue\Code\CodeGenerator} with something
     * that needs none, so it has none to declare — the guarantee `nextval` gave is not
     * inherited, and this is where that becomes visible instead of failing on apply.
     */
    public function supportsSequences(): bool
    {
        return $this->platform->supportsSequences();
    }

    public function createSequence(string $name): Sequence
    {
        return $this->schema->createSequence($name);
    }

    public function hasSequence(string $name): bool
    {
        return $this->schema->hasSequence($name);
    }

    public function dropSequence(string $name): void
    {
        $this->schema->dropSequence($name);
    }
}
