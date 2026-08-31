<?php

declare(strict_types=1);

namespace Ajajaj\Identity\Exception;

/**
 * No role carries the name something asked for.
 *
 * A runtime exception rather than an API problem: roles are named by code that bootstraps an
 * installation, not by client input, so this reaches an operator on a console rather than a
 * client over HTTP. The message names the migration because that is the actual remedy — the
 * role is seeded by a basic-data migration, and a database that has not run it has no roles at
 * all rather than the wrong ones.
 */
final class RoleNotFound extends \RuntimeException
{
    public function __construct(string $name)
    {
        parent::__construct(\sprintf(
            'No role named "%s" exists. Roles are seeded by the basic-data migrations, so run '
            . '`make migrate` before creating an administrator — on a database that has not run '
            . 'them there are no roles at all.',
            $name,
        ));
    }
}
