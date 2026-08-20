#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Lists migrations that would run no SQL. Exits 1 if it found any.
 *
 * Usage: php bin/list-empty-migrations.php <migrations-dir>
 *
 * "Empty" means what the migration runner means by it, which is not "zero bytes": a file
 * of nothing but comments is empty, and a comment above a real statement is not. Rather
 * than guess at that, this reuses the pattern Nextras' own BaseDriver::loadFile() uses to
 * skip between statements — see $space there. A file consisting only of those runs no
 * query, which is exactly the condition SqlHandler::execute() throws on.
 *
 * Deliberately no vendor/autoload.php: this is one regex, and requiring the container to
 * boot would make a check of static files depend on a working database.
 */

$directory = $argv[1] ?? null;

if ($directory === null || !\is_dir($directory)) {
    \fwrite(\STDERR, \sprintf("Usage: php %s <migrations-dir>\n", $argv[0]));

    exit(2);
}

// Copied verbatim from Nextras\Migrations\Drivers\BaseDriver::loadFile(). Whitespace, a
// block comment, or a line comment in either accepted spelling.
$space = "(?:\\s|/\\*.*\\*/|(?:#|-- )[^\\n]*(?:\\n|\\z)|--(?:\\n|\\z))";
$nothingButSpace = "~\\A{$space}*\\z~s";

$migrations = \glob($directory . '/*/*.sql');

if ($migrations === false) {
    \fwrite(\STDERR, \sprintf("Cannot read migrations from %s\n", $directory));

    exit(2);
}

\sort($migrations);

$empty = [];

foreach ($migrations as $migration) {
    $sql = \file_get_contents($migration);

    if ($sql === false) {
        \fwrite(\STDERR, \sprintf("Cannot read %s\n", $migration));

        exit(2);
    }

    if (\preg_match($nothingButSpace, $sql) === 1) {
        $empty[] = $migration;
    }
}

if ($empty === []) {
    exit(0);
}

\printf("These migrations would run no SQL:\n\n");

foreach ($empty as $migration) {
    \printf("  %s\n", $migration);
}

\printf(
    "\nDelete them, or fill them in. A migration that does nothing still records itself\n"
    . "as executed, so it is skipped forever once any database has seen it.\n",
);

exit(1);
