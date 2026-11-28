<?php

declare(strict_types=1);

namespace Ajajaj\MariaDbPort\Catalogue\Code;

use Ajajaj\Catalogue\Code\CodeGenerator;
use Ajajaj\Catalogue\Code\CodeSequenceName;
use Doctrine\DBAL\Connection;

/**
 * Unlike the PostgreSQL generator this creates no sequence: on MariaDB
 * `CREATE SEQUENCE IF NOT EXISTS` commits the open transaction, even when the sequence
 * exists. A prefix therefore needs its migration before its first code.
 */
readonly class MariaDbSequenceCodeGenerator implements CodeGenerator
{
    public function __construct(
        private Connection $connection,
        private int $width = 6,
    ) {}

    public function generate(string $prefix): string
    {
        $sequence = $this->connection->quoteSingleIdentifier(CodeSequenceName::forPrefix($prefix));

        $next = $this->connection->fetchOne(\sprintf('SELECT NEXTVAL(%s)', $sequence));
        \assert(\is_int($next) || \is_string($next));

        return \str_pad((string) (int) $next, $this->width, '0', \STR_PAD_LEFT);
    }
}
