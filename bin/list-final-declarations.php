#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Lists `final` in PHP files. Exits 1 if it found any, 2 if it could not look.
 *
 * Usage: php bin/list-final-declarations.php <file-or-directory>...
 *
 * Reads `.php` files, and files with no extension that start with `<?php` or with a shebang
 * line holding `php`. Asked of PHP's own parser, so the word in a comment or a string is not
 * found, nor where it names a class constant, an enum case, a method or an argument.
 */

$paths = \array_slice($argv, 1);

if ($paths === []) {
    \fwrite(\STDERR, \sprintf("Usage: php %s <file-or-directory>...\n", $argv[0]));

    exit(2);
}

// Symfony writes it, `final` classes included, whenever it builds a debug container.
$generated = \realpath(__DIR__ . '/../config/reference.php');

$files = [];

foreach ($paths as $path) {
    if (\is_file($path)) {
        $files[] = $path;
    } elseif (\is_dir($path)) {
        /** @var iterable<SplFileInfo> $found */
        $found = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));

        foreach ($found as $file) {
            $files[] = $file->getPathname();
        }
    } else {
        \fwrite(\STDERR, \sprintf("No such file or directory: %s\n", $path));

        exit(2);
    }
}

\sort($files);

$declarations = [];

foreach ($files as $file) {
    $extension = \pathinfo($file, \PATHINFO_EXTENSION);

    if (($extension !== 'php' && $extension !== '') || ($generated !== false && \realpath($file) === $generated)) {
        continue;
    }

    $source = \file_get_contents($file);

    if ($source === false) {
        \fwrite(\STDERR, \sprintf("Cannot read %s\n", $file));

        exit(2);
    }

    // A console script carries no extension: its first line says what it is.
    if ($extension === '' && \preg_match('/\A(#![^\n]*php|<\?php)/', $source) !== 1) {
        continue;
    }

    // Without TOKEN_PARSE the word is a keyword even where it is only a name.
    try {
        $tokens = PhpToken::tokenize($source, \TOKEN_PARSE);
    } catch (CompileError $error) {
        \fwrite(\STDERR, \sprintf("Cannot parse %s:%d: %s\n", $file, $error->getLine(), $error->getMessage()));

        exit(2);
    }

    foreach ($tokens as $token) {
        if ($token->is(\T_FINAL)) {
            $declarations[] = $file . ':' . $token->line;
        }
    }
}

if ($declarations === []) {
    exit(0);
}

\printf("`final` is forbidden here:\n\n");

foreach ($declarations as $declaration) {
    \printf("  %s\n", $declaration);
}

\printf(
    "\nRemove the keyword; CLAUDE.md says why. To leave something out of the published\n"
    . "contract, mark it @internal.\n",
);

exit(1);
