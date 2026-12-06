#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Rewrites every page's quoted code blocks from the files they name. `make sync-doc-snippets`
 * runs it; the suite fails on a page this would change.
 */

use Ajajaj\Tests\Docs\DocumentationSnippets;

require \dirname(__DIR__) . '/vendor/autoload.php';

$projectRoot = \dirname(__DIR__);
$snippets = new DocumentationSnippets($projectRoot);

foreach ($snippets->pages() as $page) {
    $path = $projectRoot . '/' . $page;
    $current = (string) \file_get_contents($path);
    $rendered = $snippets->render($current);

    if ($rendered !== $current) {
        \file_put_contents($path, $rendered);
        echo 'updated ', $page, "\n";
    }
}
