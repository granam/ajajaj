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
 * The visible consequence of that safety is gaps — a rolled-back create burns its number.
 * That is correct: a code is an identifier, not a count of products.
 *
 * **These sequences are invisible to Doctrine's schema tooling**, because they are created
 * here at runtime and mapped to no entity. Two consequences, both expected and neither a
 * fault to fix:
 *
 *  - `doctrine:migrations:diff` believes the sequence is an orphan and emits
 *    `DROP SEQUENCE product_code_seq CASCADE` into every generated migration. Dropping it
 *    stops product creation dead — delete that line before committing the migration;
 *  - `doctrine:schema:validate` reports the database as out of sync for the same reason, and
 *    will keep doing so. Read its output rather than its exit code: the only legitimate
 *    difference is that DROP SEQUENCE line.
 */
final readonly class SequenceCodeGenerator implements CodeGenerator
{
    public function __construct(
        private Connection $connection,
        /** Zero-padded width, so codes sort lexically as well as numerically. */
        private int $width = 6,
    ) {
    }

    public function generate(string $prefix): string
    {
        $sequence = \sprintf('%s_code_seq', $prefix);

        // Created on demand rather than in a migration: a new prefix is a code change, and
        // requiring a migration for it would make adding one a deployment.
        $this->connection->executeStatement(\sprintf('CREATE SEQUENCE IF NOT EXISTS %s', $sequence));

        $next = (int) $this->connection->fetchOne(\sprintf('SELECT nextval(%s)', $this->connection->quote($sequence)));

        return \str_pad((string) $next, $this->width, '0', \STR_PAD_LEFT);
    }
}
