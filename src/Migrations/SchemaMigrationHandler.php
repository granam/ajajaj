<?php

declare(strict_types=1);

namespace Ajajaj\Migrations;

use Nextras\Migrations\Entities\File;
use Nextras\Migrations\IExtensionHandler;

/**
 * Runs a `.schema.php` migration: includes the file, renders what it declares, applies it.
 *
 * Registered as a nextras extension handler beside `sql` and `php`, so a rendered migration is
 * discovered, ordered, checksummed and recorded exactly as a `.sql` one is — the whole
 * mechanism is unchanged and only the spelling of the statements is deferred.
 *
 * **The checksum is of the file, not of the SQL**, which is what makes this safe across
 * engines: nextras hashes the file's bytes, so the same migration carries one checksum
 * wherever it runs. A checksum over the rendered statements would differ per platform and
 * every port would report its whole history as tampered with.
 *
 * A file returns its migration rather than executing anything itself. That keeps the file
 * declarative and testable — the returned object can be rendered against any platform in a
 * test without a database — and it is why the "return the number of queries" contract of
 * {@see \Nextras\Migrations\Extensions\PhpHandler} is not reused: a rendered migration does
 * not know its query count until something renders it.
 */
readonly class SchemaMigrationHandler implements IExtensionHandler
{
    public function __construct(private SchemaMigrationRenderer $renderer) {}

    public function execute(File $file): int
    {
        $migration = $this->load($file->path);

        // Zero statements is allowed, unlike SqlHandler's empty file, and the asymmetry is the
        // point: a rendered migration produces none whenever its guard is already satisfied —
        // the index present, the sequence belonging to an engine that has none — which is the
        // normal case on the database a port migrates first. That is indistinguishable at
        // runtime from a migration that declared nothing at all, since both leave the schema
        // untouched, so refusing here would abort correct migrations to catch a mistake
        // bin/check-empty-migrations.sh already catches before it is committed.
        return $this->renderer->execute($this->renderer->render($migration));
    }

    private function load(string $path): SchemaMigration
    {
        // No local variables in scope beyond $path: an included file that accidentally read
        // one would work here and break the moment this method changed, which is the sort of
        // coupling an include makes invisible.
        $returned = require $path;

        if (!$returned instanceof SchemaMigration) {
            throw new Exceptions\MigrationIsNotSchemaMigration($path, $returned);
        }

        return $returned;
    }
}
