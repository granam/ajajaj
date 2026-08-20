<?php

declare(strict_types=1);

use PhpCsFixer\Fixer\Import\NoUnusedImportsFixer;
use PhpCsFixer\Fixer\Import\OrderedImportsFixer;
use PhpCsFixer\Fixer\Phpdoc\PhpdocLineSpanFixer;
use PhpCsFixer\Fixer\Strict\DeclareStrictTypesFixer;
use Symplify\EasyCodingStandard\Config\ECSConfig;

/**
 * PER-CS 2.0 and nothing beyond it that would rewrite code already written to a
 * deliberate shape. The codebase was PSR-12 by hand before any of this ran, so the
 * job here is to stop style being reviewable content — not to impose a second
 * opinion on top of the one already in the tree.
 *
 * Rules added on top of the standard are each here because they catch something a
 * reviewer would otherwise have to notice: an unused import, an import list drifting
 * out of order, a missing strict_types.
 */
return ECSConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
        __DIR__ . '/config',
        __DIR__ . '/public',
        __DIR__ . '/migrations',
    ])
    ->withRootFiles()
    ->withPhpCsFixerSets(perCS20: true)
    ->withRules([
        DeclareStrictTypesFixer::class,
        NoUnusedImportsFixer::class,
    ])
    ->withConfiguredRule(OrderedImportsFixer::class, [
        'imports_order' => ['class', 'function', 'const'],
        'sort_algorithm' => 'alpha',
    ])
    // A single-line docblock is the normal shape for `@var` and one-line `@return`,
    // and this project writes plenty of both. PER-CS does not ask for multi-line.
    ->withSkip([
        PhpdocLineSpanFixer::class,
    ]);
