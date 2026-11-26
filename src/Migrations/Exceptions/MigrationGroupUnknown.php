<?php

declare(strict_types=1);

namespace Ajajaj\Migrations\Exceptions;

use Nextras\Migrations\Entities\Group;

/**
 * A migration was asked for in a group nothing configures.
 *
 * Reached from a console command rather than from client input, so it names the groups that
 * do exist: the mistake is nearly always a typo or a group the migration set left behind,
 * and both are answered by the list.
 */
class MigrationGroupUnknown extends \RuntimeException
{
    /**
     * @param list<Group> $available
     */
    public function __construct(string $name, array $available)
    {
        $names = \array_map(static fn(Group $group): string => $group->name, $available);
        \sort($names, \SORT_STRING);

        parent::__construct(\sprintf(
            'No migration group named "%s". Configured groups: %s.',
            $name,
            $names === [] ? '(none)' : \implode(', ', $names),
        ));
    }
}
