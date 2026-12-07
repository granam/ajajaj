<?php

declare(strict_types=1);

namespace Ajajaj\Catalogue\Code;

use Doctrine\DBAL\Connection;

/**
 * Draws codes from a PostgreSQL sequence, one per prefix.
 *
 * A sequence rather than `SELECT MAX(code) + 1`: nextval is transaction-safe and never
 * returns the same value twice, even when the surrounding transaction rolls back. The
 * max-plus-one form races the moment two requests create a product at the same instant,
 * and under FrankenPHP worker mode there are many concurrent requests by construction.
 *
 * That property, not the syntax, is what a port to another engine has to replace. MySQL
 * has no sequences, and the usual substitute, a counter table, rolls back with its
 * transaction: every create waits on one row, and a rolled-back code is reused. A port implements
 * {@see CodeGenerator} with whatever its engine can guarantee and decides what to do about
 * that difference; it is a change of guarantee rather than of dialect, which is why this
 * sits behind an interface rather than being rewritten in place.
 * MariaDB has sequences and keeps the property, but a port there must not create one while
 * generating: that commits the open transaction. See docs/database-engine.md.
 *
 * The visible consequence of that safety is gaps — a rolled-back create burns its number.
 * That is correct: a code is an identifier, not a count of products.
 *
 * **A prefix used here must be declared**, via {@see DeclaresCodeSequences}. These
 * sequences are mapped to no entity, so Doctrine would otherwise report each one as an
 * orphan and offer to drop it — which stops product creation dead.
 * `CodeSequenceSchemaListener` turns the declaration into a sequence the expected schema
 * contains, so `doctrine:schema:validate` passes on a database that has actually created
 * something. An undeclared prefix fails that command, which is the intended way to find out.
 */
readonly class SequenceCodeGenerator implements CodeGenerator
{
    public function __construct(
        private Connection $connection,
        /** Zero-padded width, so codes sort lexically as well as numerically. */
        private int $width = 6,
    ) {}

    public function generate(string $prefix): string
    {
        $sequence = CodeSequenceName::forPrefix($prefix);

        // Not redundant with the migration that also builds it: this is what keeps a
        // database that has not yet been migrated creating products instead of erroring,
        // while the migration is what lets Doctrine expect the sequence. Neither half is
        // load-bearing alone.
        $this->connection->executeStatement(\sprintf('CREATE SEQUENCE IF NOT EXISTS %s', $sequence));

        // nextval() is a bigint, which pdo_pgsql hands back as a string on a 32-bit
        // platform and as an int otherwise; both cast to the same number here.
        $next = $this->connection->fetchOne(\sprintf('SELECT nextval(%s)', $this->connection->quote($sequence)));
        \assert(\is_int($next) || \is_string($next));

        return \str_pad((string) (int) $next, $this->width, '0', \STR_PAD_LEFT);
    }
}
