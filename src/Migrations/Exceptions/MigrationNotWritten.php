<?php

declare(strict_types=1);

namespace Ajajaj\Migrations\Exceptions;

/**
 * A generated migration could not be written to disk.
 *
 * Thrown rather than returning a path nothing was written to: the caller's next act is to
 * read the file back — `make check-missing-migrations` asserts it is empty — and a missing
 * file read as "no entity changes" would turn a broken checkout into a passing check.
 */
class MigrationNotWritten extends \RuntimeException
{
    public function __construct(string $path)
    {
        parent::__construct(\sprintf(
            'Could not write the generated migration to "%s". It is written under a dot-prefixed '
            . 'temporary name first, so any remnant is hidden from the migration runner rather '
            . 'than breaking it.',
            $path,
        ));
    }
}
