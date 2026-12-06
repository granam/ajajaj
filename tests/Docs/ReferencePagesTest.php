<?php

declare(strict_types=1);

namespace Ajajaj\Tests\Docs;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A reference page lists exactly what the code declares: a name added without a page entry fails,
 * and so does an entry whose name has gone.
 */
class ReferencePagesTest extends KernelTestCase
{
    private function declarations(): PublishedDeclarations
    {
        return self::getContainer()->get('ajajaj.test.published_declarations');
    }

    /**
     * The code spans in the first `$columns` cells of each table row, joined by a space.
     *
     * @return list<string>
     */
    private static function tableEntries(string $page, int $columns = 1): array
    {
        $markdown = (string) \file_get_contents(\dirname(__DIR__, 2) . '/' . DocumentationSnippets::PAGES . '/' . $page);
        $entries = [];

        foreach (\explode("\n", $markdown) as $line) {
            if (!\str_starts_with($line, '|')) {
                continue;
            }

            $cells = \array_slice(\explode('|', $line), 1, $columns);
            $names = [];

            foreach ($cells as $cell) {
                if (\preg_match('/^\s*`([^`]+)`\s*$/', $cell, $match) === 1) {
                    $names[] = $match[1];
                }
            }

            if (\count($names) === $columns) {
                $entries[] = \implode(' ', $names);
            }
        }

        return $entries;
    }

    /**
     * @param list<string> $expected
     * @param list<string> $actual
     */
    private static function assertSameNames(array $expected, array $actual, string $page): void
    {
        \sort($expected);
        \sort($actual);

        self::assertNotSame([], $expected);
        self::assertSame($expected, $actual, \sprintf('%s lists other names than the code declares.', $page));
    }

    #[Test]
    public function every_problem_type_is_on_its_page(): void
    {
        self::assertSameNames(
            \array_map(static fn(string $slug): string => '/errors/' . $slug, $this->declarations()->problemTypeSlugs()),
            self::tableEntries('reference/problem-types.md'),
            'reference/problem-types.md',
        );
    }

    #[Test]
    public function every_query_parameter_is_on_its_page(): void
    {
        self::assertSameNames(
            $this->declarations()->queryParameters(),
            self::tableEntries('reference/query-parameters.md', 2),
            'reference/query-parameters.md',
        );
    }

    #[Test]
    public function every_code_sequence_is_on_its_page(): void
    {
        self::assertSameNames(
            $this->declarations()->codeSequencePrefixes(),
            self::tableEntries('reference/code-sequences.md'),
            'reference/code-sequences.md',
        );
    }
}
