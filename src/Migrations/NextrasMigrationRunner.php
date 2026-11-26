<?php

declare(strict_types=1);

namespace Ajajaj\Migrations;

use Nextras\Migrations\Engine\Runner;
use Nextras\Migrations\Entities\Group;
use Nextras\Migrations\IConfiguration;
use Nextras\Migrations\IDriver;
use Nextras\Migrations\IPrinter;
use Psr\Clock\ClockInterface;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * The default {@see MigrationRunner}: `nextras/migrations` against PostgreSQL.
 *
 * It holds the same three pieces the bundle's own commands hold — a driver, a configuration
 * and a printer — and differs only in being reached through an interface, so a port repoints
 * one service rather than replacing every caller.
 *
 * The driver is deliberately not configurable from the environment. The bundle's extension
 * indexes a compile-time map of driver classes with that value, so an env-var placeholder
 * arrives unresolved and the container fails to compile outright; a port changes the literal
 * in `config/packages/nextras_migrations.yaml`. That constraint is the bundle's own, and it
 * is among the reasons this seam exists rather than the driver alone being the extension
 * point.
 */
readonly class NextrasMigrationRunner implements MigrationRunner
{
    public function __construct(
        private IDriver $driver,
        private IConfiguration $configuration,
        private IPrinter $printer,
        private ClockInterface $clock,
    ) {}

    public function continue(): void
    {
        $this->run(Runner::MODE_CONTINUE);
    }

    public function reset(): void
    {
        $this->run(Runner::MODE_RESET);
    }

    /**
     * Two deliberate departures from what the bundle's own `migrations:create` does, both
     * narrowings rather than omissions:
     *
     * The group is matched **exactly**, where nextras resolves a prefix (`s` → `structures`)
     * and throws on an ambiguous one. Every caller here spells the group in full, and an
     * abbreviation whose meaning changes when a group is added is a poor thing to have in a
     * Makefile; the refusal names the configured groups instead.
     *
     * The file is written **flat** into the group directory, where nextras additionally
     * supports `<dir>/Y/` and `<dir>/Y/m/` layouts when it finds such subdirectories. This
     * set is flat and stays flat — the ordering that matters is by filename across groups,
     * which subdirectories only obscure.
     */
    public function create(string $group, string $label): string
    {
        $resolved = $this->group($group);

        // The generator decides the extension as well as the content: a port supplying one
        // that emits PHP would otherwise get a `.sql` file, which the runner then hands to
        // the SQL handler to execute.
        $extension = $resolved->generator?->getExtension() ?? 'sql';
        $path = $resolved->directory . '/' . $this->fileName($label, $extension);

        // The generator is what compares the entities against the migrated schema; a group
        // configured without one can only ever produce an empty migration.
        $content = $resolved->generator?->generateContent() ?? '';

        $directory = \dirname($path);

        if (!@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new Exceptions\MigrationDirectoryNotCreated($directory);
        }

        // Refused rather than overwritten. The filename resolves to one second, so two diffs
        // in the same second with the same label — which the fixed labels in
        // `make create-migration` and `bin/check-missing-migrations.sh` make reachable — would
        // otherwise have the second silently replace the first.
        if (file_exists($path)) {
            throw new Exceptions\MigrationAlreadyExists($path);
        }

        // Written under a temporary name and renamed into place, because a migration is
        // discovered by being a file in this directory: a process killed mid-write would
        // otherwise leave a truncated one under a valid timestamped name, which the next
        // reset replays as though it were whole. `rename` within one directory is atomic.
        //
        // The temporary name is dot-prefixed because it sits in the directory the runner
        // scans, and a leaked `foo.sql.tmp` matches no registered extension — which fails
        // *every* later migration run rather than the one that leaked it. Nextras' Finder
        // skips items whose first character is a dot, so a leak stays inert.
        $temporary = $directory . '/.' . basename($path) . '.tmp';

        if (file_put_contents($temporary, $content) !== \strlen($content)) {
            @unlink($temporary);

            throw new Exceptions\MigrationNotWritten($path);
        }

        if (!rename($temporary, $path)) {
            @unlink($temporary);

            throw new Exceptions\MigrationNotWritten($path);
        }

        return $path;
    }

    /**
     * @param Runner::MODE_* $mode
     */
    private function run(string $mode): void
    {
        new Runner($this->driver, $this->printer)->run($mode, $this->configuration);
    }

    private function group(string $name): Group
    {
        foreach ($this->configuration->getGroups() as $group) {
            if ($group->name === $name) {
                return $group;
            }
        }

        throw new Exceptions\MigrationGroupUnknown($name, $this->configuration->getGroups());
    }

    /**
     * Timestamp-first, so the runner's filename ordering is chronological — it orders every
     * migration by name across all groups, using the group dependency only to break ties.
     *
     * The label is slugged rather than trusted: it reaches here from a console argument, and
     * a filename carrying spaces or diacritics breaks the shell globs the callers use to find
     * it (`make create-migration` matches `*-rename-me.sql`) long before anyone notices it is
     * ugly.
     */
    private function fileName(string $label, string $extension): string
    {
        $slug = new AsciiSlugger('en')->slug($label)->lower()->toString();

        if ($slug === '') {
            throw new Exceptions\MigrationLabelUnusable($label);
        }

        return $this->clock->now()->format('Y-m-d-His-') . $slug . '.' . $extension;
    }
}
