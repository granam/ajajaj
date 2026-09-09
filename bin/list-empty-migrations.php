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
 * A rendered `.schema.php` migration is asked only whether it returns a SchemaMigration,
 * because the fuller question needs a database and this check must not: rendering one to see
 * whether it declares anything requires the schema the database *currently* has, and a
 * migration changing an existing table throws `TableDoesNotExist` against an empty one.
 *
 * That half is genuinely not covered anywhere, and it is worth saying so rather than implying
 * otherwise: at runtime a migration declaring nothing and one whose guard is already satisfied
 * both render zero statements and both leave the schema untouched, so nothing can separate
 * them there either. Refusing an empty render would abort correct migrations — the satisfied
 * guard is the normal case on the database a port migrates first. What is caught here is the
 * mistake actually made: a file committed before it was filled in.
 *
 * Deliberately no container: the autoloader is required only when a rendered migration is
 * present, so this stays a check of static files rather than one needing a working
 * database.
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
$rendered = \glob($directory . '/*/*.schema.php');

if ($migrations === false || $rendered === false) {
    \fwrite(\STDERR, \sprintf("Cannot read migrations from %s\n", $directory));

    exit(2);
}

\sort($migrations);
\sort($rendered);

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

if ($rendered !== []) {
    require __DIR__ . '/../vendor/autoload.php';

    foreach ($rendered as $migration) {
        // Included rather than parsed, because what has to be true is that the file *returns*
        // the migration — the one thing a half-written one gets wrong, and PHP hands back `1`
        // from a bare require, which no amount of reading the source would reveal.
        $declared = require $migration;

        if (!$declared instanceof Ajajaj\Migrations\SchemaMigration) {
            $empty[] = $migration;
        }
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
