<?php

declare(strict_types=1);

namespace Ajajaj\Authorization\Permission\Exceptions;

use Ajajaj\Authorization\Permission\DeclaresPermissions;

/**
 * A permission nobody declared.
 *
 * Almost always one of two things, and the message names both because the remedy differs:
 * a typo in an attribute, or a module whose declaration is not registered. The second is
 * the one worth spelling out — a `DeclaresPermissions` implementation that is somehow not
 * tagged looks exactly like a typo from the call site, and the investigation then goes to
 * the endpoint rather than to the wiring.
 */
class PermissionNotDeclared extends \LogicException
{
    /**
     * @param list<string> $declared
     */
    public function __construct(string $name, array $declared)
    {
        parent::__construct(\sprintf(
            'No module declares the permission "%s". Either it is misspelled, or the module '
            . 'that owns it does not implement %s — implementing that interface is the whole '
            . 'registration, so a declaration written but not reachable as a service leaves the '
            . 'name undeclared while looking correct. Declared: %s.',
            $name,
            DeclaresPermissions::class,
            $declared === [] ? 'nothing' : \implode(', ', $declared),
        ));
    }
}
