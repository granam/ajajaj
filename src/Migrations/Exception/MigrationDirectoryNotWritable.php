<?php

declare(strict_types=1);

namespace Ajajaj\Migrations\Exception;

/**
 * A migration group's directory does not exist and could not be created.
 *
 * Separate from {@see MigrationNotWritten} because the remedies differ: this one is about the
 * parent, usually a permissions problem or a group configured to point somewhere that is not
 * there, while the other means the file itself could not be written.
 */
class MigrationDirectoryNotWritable extends \RuntimeException
{
    public function __construct(string $directory)
    {
        parent::__construct(\sprintf(
            'The migration directory "%s" does not exist and could not be created. Check the '
            . 'path the group is configured with, and that its parent is writable.',
            $directory,
        ));
    }
}
