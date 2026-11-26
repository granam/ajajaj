<?php

declare(strict_types=1);

namespace Ajajaj\Migrations\Exceptions;

use Ajajaj\Migrations\SchemaMigration;

/**
 * A `.schema.php` migration did not return a {@see SchemaMigration}.
 *
 * Almost always a file that changed the schema itself and returned nothing, which PHP hands
 * back as `1` from a bare `require`. That mistake would otherwise be silent in the worst
 * possible way: the runner records the migration as executed, so it is skipped forever on
 * every database that saw it, while the change it was supposed to make never happened.
 */
class MigrationIsNotSchemaMigration extends \RuntimeException
{
    public function __construct(string $path, mixed $returned)
    {
        parent::__construct(\sprintf(
            'The migration "%s" returned %s instead of a %s. A rendered migration declares its '
            . 'change and returns it, rather than executing anything itself — the runner renders '
            . 'it for whichever platform is connected.',
            $path,
            \get_debug_type($returned),
            SchemaMigration::class,
        ));
    }
}
