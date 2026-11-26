<?php

declare(strict_types=1);

namespace Ajajaj\Authorization\Permission\Exceptions;

use Ajajaj\Authorization\Permission\Permission;
use Ajajaj\Authorization\Permission\PermissionRegistry;
use Ajajaj\Authorization\Permission\PermissionVerb;

/**
 * A permission name that is not one.
 *
 * A `LogicException` rather than an API problem, because a permission name is never client
 * input: it is written in a declaration or an attribute, so a bad one is a programming
 * error found while the container compiles, not a request to refuse. The day a name does
 * arrive from outside — a role edited through an admin API — that endpoint validates
 * against {@see PermissionRegistry} and raises its own problem, and this stays what it is.
 *
 * Each message names the offending part rather than only the whole, because the whole is
 * usually right in three of its four components and reading which one is wrong out of
 * `catalogue.product:writ` is exactly the kind of noticing this saves.
 */
class PermissionNameMalformed extends \LogicException
{
    public static function missingVerb(string $name): self
    {
        return new self(\sprintf(
            'The permission "%s" names no operation. Write it as "module.resource:operation", '
            . 'for instance "catalogue.product:write".',
            $name,
        ));
    }

    public static function missingModule(string $name): self
    {
        return new self(\sprintf(
            'The permission "%s" names no module. Write it as "module.resource:operation" — the '
            . 'module prefix is what keeps two modules\' resources of the same name apart, so '
            . '"product:write" is ambiguous where "catalogue.product:write" is not.',
            $name,
        ));
    }

    public static function unknownVerb(string $name, string $verb): self
    {
        return new self(\sprintf(
            'The permission "%s" names the operation "%s", which is not one of: %s, or "%s". '
            . 'Operations are a closed set so that a vocabulary generated from resources × verbs '
            . 'cannot drift in naming.',
            $name,
            $verb,
            \implode(', ', \array_map(
                static fn(PermissionVerb $known): string => '"' . $known->value . '"',
                PermissionVerb::cases(),
            )),
            Permission::WILDCARD,
        ));
    }

    public static function badComponent(string $name, string $part, string $value): self
    {
        return new self(\sprintf(
            'The permission "%s" has "%s" as its %s, which may hold only lowercase letters, '
            . 'digits and underscores, or be "%s". The separators "." and ":" are excluded so a '
            . 'name can always be split back into the parts it was built from.',
            $name,
            $value,
            $part,
            Permission::WILDCARD,
        ));
    }
}
