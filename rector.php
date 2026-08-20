<?php

declare(strict_types=1);

use Rector\CodeQuality\Rector\Catch_\ThrowWithPreviousExceptionRector;
use Rector\CodeQuality\Rector\ClassMethod\LocallyCalledStaticMethodToNonStaticRector;
use Rector\CodeQuality\Rector\FuncCall\SortCallLikeNamedArgsRector;
use Rector\CodeQuality\Rector\Identical\FlipTypeControlToUseExclusiveTypeRector;
use Rector\Config\RectorConfig;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;

/**
 * Mechanical upgrade help for a project pinned to an LTS it will sit on for years.
 *
 * PHP and general quality sets only. Symfony's own rules live in a separate package
 * (`driftingly/rector-symfony`) and are not installed: the framework is already on the
 * LTS this project intends to stay on, so there is no version jump for them to mechanise.
 *
 * Deliberately not part of `make static`: Rector rewrites code, and a check that fails
 * because a rule *would* change something is a different thing from a violation. It runs
 * from `make fix` (and `make rector-dry` to see what it would do) so its output is always
 * a diff someone reads.
 */
return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
    ])
    ->withPhpSets(php84: true)
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        typeDeclarations: true,
    )
    ->withSymfonyContainerXml(__DIR__ . '/build/test/Ajajaj_KernelTestDebugContainer.xml')
    ->withSkip([
        // Rewrites `$x !== null` into `$x instanceof SomeClass`, which this project
        // forbids outright: an `instanceof` guard couples the check to a concrete class,
        // so widening the declared type later turns the check silently false rather than
        // failing. See the `instanceof` vs `null` section of CLAUDE.md.
        FlipTypeControlToUseExclusiveTypeRector::class,

        // A private helper that reads no state is written `static` here on purpose —
        // it says so in the signature, and demoting it loses that.
        LocallyCalledStaticMethodToNonStaticRector::class,

        // Promotion moves a property into the signature but drops the comments attached
        // to it — on Product::$code it deleted the paragraph explaining why the code
        // pattern is deliberately permissive, and folded the surviving docblock into the
        // `__construct(` line. This codebase keeps its reasoning next to the property it
        // explains, so promotion is a decision for a human to make case by case.
        ClassPropertyAssignToConstructorPromotionRector::class,

        // Reorders named arguments to match the declaration. Named arguments exist so a
        // call can read in the order that explains it — the OpenAPI operations here put
        // `responses` where the reader is looking for them — and there is no correctness
        // gain to trade that for.
        SortCallLikeNamedArgsRector::class,

        // Fills in an exception's `$code` from the previous exception's, which is a
        // different exception's number attached to this one. `previous:` is already
        // passed everywhere it matters, by hand and on purpose.
        ThrowWithPreviousExceptionRector::class,
    ]);
