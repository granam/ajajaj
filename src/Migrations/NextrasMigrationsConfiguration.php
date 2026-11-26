<?php

declare(strict_types=1);

namespace Ajajaj\Migrations;

use Nextras\Migrations\Entities\Group;
use Nextras\Migrations\Extensions\SqlHandler;
use Nextras\Migrations\IConfiguration;
use Nextras\Migrations\IDiffGenerator;
use Nextras\Migrations\IDriver;
use Nextras\Migrations\IExtensionHandler;

/**
 * The migration groups and the handlers that run their files.
 *
 * Replaces `Nextras\Migrations\Configurations\DefaultConfiguration`, which is `@deprecated`
 * upstream and — the reason it had to be replaced rather than extended — builds its handler
 * list inside a private method with no way to add one. A rendered migration needs a handler of
 * its own, so registration had to move somewhere reachable.
 *
 * The groups are the same three with the same dependencies, because those are the project's
 * rather than the library's: `structures` before `basic-data` before `dummy-data`.
 */
readonly class NextrasMigrationsConfiguration implements IConfiguration
{
    public function __construct(
        private string $directory,
        private IDriver $driver,
        private SchemaMigrationHandler $schemaMigrationHandler,
        private ?IDiffGenerator $structureDiffGenerator = null,
        private bool $withDummyData = false,
    ) {}

    /**
     * @return list<Group>
     */
    public function getGroups(): array
    {
        $structures = new Group();
        $structures->enabled = true;
        $structures->name = 'structures';
        $structures->directory = $this->directory . '/structures';
        $structures->dependencies = [];
        $structures->generator = $this->structureDiffGenerator;

        $basicData = new Group();
        $basicData->enabled = true;
        $basicData->name = 'basic-data';
        $basicData->directory = $this->directory . '/basic-data';
        $basicData->dependencies = ['structures'];

        $dummyData = new Group();
        $dummyData->enabled = $this->withDummyData;
        $dummyData->name = 'dummy-data';
        $dummyData->directory = $this->directory . '/dummy-data';
        $dummyData->dependencies = ['structures', 'basic-data'];

        return [$structures, $basicData, $dummyData];
    }

    /**
     * Nextras' plain `php` handler is deliberately not registered, and this is a trade rather
     * than an omission.
     *
     * The Finder matches an extension by suffix and throws when two match one file, so
     * `…-init.schema.php` is refused as ambiguous while both are registered — in either order,
     * verified rather than assumed, so this cannot be resolved by listing one first. The
     * alternatives were an extension plain `php` cannot match, or dropping the handler nothing
     * uses.
     *
     * Nothing uses it: there is no `.php` migration in the set, and a *data* migration is
     * `.sql` by this design's own scope rule (docs/platform-rendered-migrations.md), since
     * rows are what a rendered migration deliberately cannot express. A shop that wants
     * arbitrary PHP in a migration registers the handler back under an extension of its own.
     *
     * Keeping the `.php` suffix is what lets PHPStan analyse a rendered migration, which
     * `migrations` in `phpstan.dist.neon` now asks it to do — worth more here than elsewhere,
     * since these files carry the conditionals that decide whether a migration applies.
     *
     * The trap this leaves: any file named `*.php` under a migrations directory now fails
     * *every* run with "No extension matched", rather than only its own.
     *
     * @return array<string, IExtensionHandler>
     */
    public function getExtensionHandlers(): array
    {
        return [
            'schema.php' => $this->schemaMigrationHandler,
            'sql' => new SqlHandler($this->driver),
        ];
    }
}
