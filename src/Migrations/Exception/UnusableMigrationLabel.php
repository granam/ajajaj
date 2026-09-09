<?php

declare(strict_types=1);

namespace Ajajaj\Migrations\Exception;

/**
 * A migration label slugged away to nothing.
 *
 * Refused rather than substituted with a placeholder: the label is the only human-readable
 * part of the filename, and a migration silently named after a default is one nobody can
 * find again.
 */
class UnusableMigrationLabel extends \RuntimeException
{
    public function __construct(string $label)
    {
        parent::__construct(\sprintf(
            'The label "%s" leaves nothing usable in a filename. Use letters or digits.',
            $label,
        ));
    }
}
