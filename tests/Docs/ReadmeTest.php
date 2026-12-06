<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Docs;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The README is the most-read file and once claimed a Symfony version the project never ran.
 */
class ReadmeTest extends TestCase
{
    private const string SYMFONY_VERSION_PATTERN = '/\bSymfony (\d+\.\d+)\b/';

    #[Test]
    public function every_symfony_version_it_names_is_the_one_composer_pins(): void
    {
        $projectRoot = \dirname(__DIR__, 2);
        $composer = \json_decode((string) \file_get_contents($projectRoot . '/composer.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);
        $extra = $composer['extra'] ?? null;
        self::assertIsArray($extra);
        $symfony = $extra['symfony'] ?? null;
        self::assertIsArray($symfony);
        $pinned = $symfony['require'] ?? null;
        self::assertIsString($pinned);

        \preg_match_all(self::SYMFONY_VERSION_PATTERN, (string) \file_get_contents($projectRoot . '/README.md'), $matches);

        self::assertNotSame([], $matches[1]);
        self::assertSame(
            [\str_replace('.*', '', $pinned)],
            \array_values(\array_unique($matches[1])),
        );
    }
}
